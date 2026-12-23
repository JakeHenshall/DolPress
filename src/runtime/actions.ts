import { parseSong, SONG_STACCATO } from "./song";

declare global {
  interface Window {
    wp?: { apiFetch: (args: Record<string, unknown>) => Promise<unknown> };
  }
}

// Mirrors ActionRegistry::BUILTINS; anything else is a plugin macro.
const BUILTIN_ACTIONS = new Set(["top", "print", "toggle-source", "preview", "jump", "url", "toggle-tree", "submit-form"]);

let sharedAudioCtx: AudioContext | null = null;

function audioContext(): AudioContext | null {
  const Ctor = window.AudioContext || (window as unknown as { webkitAudioContext?: typeof AudioContext }).webkitAudioContext;
  if (!Ctor) return null;
  if (!sharedAudioCtx) sharedAudioCtx = new Ctor();
  if (sharedAudioCtx.state === "suspended") void sharedAudioCtx.resume();
  return sharedAudioCtx;
}

const statuses = new WeakMap<Element, HTMLElement>();

/**
 * Tells everyone, not only screen-reader users, what a control did: the
 * message appears right after it.
 */
function report(control: HTMLElement, text: string): void {
  let status = statuses.get(control);
  if (!status?.isConnected) {
    status = document.createElement("span");
    status.className = "dolpress-status";
    status.setAttribute("role", "status");
    control.after(status);
    statuses.set(control, status);
  }
  const el = status;
  el.textContent = "";
  window.setTimeout(() => {
    el.textContent = text;
  }, 30);
}

type FrontConfig = { rest: string; nonce: string };

/**
 * POSTs JSON to a DolPress REST route. Uses wp.apiFetch where WordPress loaded
 * it (the editor) and plain fetch with the localised nonce elsewhere (the
 * frontend, where apiFetch is not enqueued). Rejects on non-2xx responses so
 * callers never report success for a 403 or 429.
 */
async function postJson(url: string, data: Record<string, unknown>): Promise<unknown> {
  if (window.wp?.apiFetch) {
    return window.wp.apiFetch({ url, method: "POST", data });
  }
  const nonce = (window as unknown as { dolpressFront?: FrontConfig }).dolpressFront?.nonce;
  const response = await fetch(url, {
    method: "POST",
    credentials: "same-origin",
    headers: { "Content-Type": "application/json", "X-WP-Nonce": nonce || "" },
    body: JSON.stringify(data),
  });
  if (!response.ok) throw new Error(`HTTP ${response.status}`);
  return response.json();
}

/** Status messages. Frontend.php localises them as dolpressFront.strings. */
export type ActionStrings = {
  saved: string;
  saveFailed: string;
  done: string;
  actionFailed: string;
  confirm: string;
  playing: string;
  stopped: string;
  noNotes: string;
};

export type ActionOptions = {
  toggleSource?: () => void;
  preview?: () => void;
  postId?: number;
  formUrl?: string;
  macroUrl?: string;
  /** The editor passes these; pages get them as dolpressFront.strings. */
  strings?: ActionStrings;
};

/**
 * Closes the web counterpart of a native menu the +X/+Q flags exit: an open
 * dialog, a popover, or failing those the enclosing collapsible tree.
 */
function closeEnclosing(button: HTMLElement): void {
  const dialog = button.closest("dialog");
  if (dialog?.open) return dialog.close();
  const pop = button.closest<HTMLElement>("[popover]");
  if (pop) return pop.hidePopover?.();
  const details = button.closest("details");
  if (details?.open) {
    details.open = false;
    details.querySelector<HTMLElement>("summary")?.focus();
  }
}

export function bindDocumentActions(root: HTMLElement, opts: ActionOptions): void {
  const s = opts.strings || (window as unknown as { dolpressFront: { strings: ActionStrings } }).dolpressFront.strings;
  const scrollBehavior = window.matchMedia("(prefers-reduced-motion: reduce)").matches ? "auto" : "smooth";

  // Plugin macros POST to the editor-only endpoint; the server re-checks the
  // allowlist. MU LE= travels as payload.value.
  const runMacro = (name: string, button: HTMLElement): void => {
    if (!opts.macroUrl || !opts.postId) return;
    const value = button.getAttribute("data-dolpress-le");
    const data: Record<string, unknown> = { postId: opts.postId, name };
    if (value !== null) data.payload = { value };
    postJson(opts.macroUrl, data)
      .then(() => report(button, s.done))
      .catch(() => report(button, s.actionFailed));
  };

  root.addEventListener("click", (event) => {
    const button = (event.target as HTMLElement).closest<HTMLElement>("[data-dolpress-action], [data-dolpress-song]");
    if (!button) return;
    const song = button.getAttribute("data-dolpress-song");
    if (song) {
      playSong(song, button, s);
      return;
    }
    const action = button.getAttribute("data-dolpress-action");
    const popup = button.hasAttribute("data-dolpress-confirm");
    // +PU on a url opens it in a new window; elsewhere it asks first.
    if (popup && action !== "url" && !window.confirm(button.textContent?.trim() || s.confirm)) {
      return;
    }
    if (action === "top") window.scrollTo({ top: 0, behavior: scrollBehavior });
    if (action === "print") window.print();
    if (action === "toggle-source") opts.toggleSource?.();
    if (action === "preview") opts.preview?.();
    if (action === "jump") {
      const target = button.getAttribute("data-dolpress-target");
      // Anchor ids repeat when several documents share a page (archives), so
      // prefer the target inside this document before falling back page-wide.
      const el = target ? root.querySelector<HTMLElement>(`#${CSS.escape(target)}`) || document.getElementById(target) : null;
      if (el) {
        el.scrollIntoView({ behavior: scrollBehavior });
        // Move keyboard/screen-reader focus with the viewport.
        if (!el.hasAttribute("tabindex")) el.setAttribute("tabindex", "-1");
        el.focus({ preventScroll: true });
      }
    }
    if (action === "url") {
      const href = button.getAttribute("data-dolpress-url");
      if (href && /^(https?:|mailto:)/i.test(href)) {
        if (popup) window.open(href, "_blank", "noopener");
        else window.location.href = href;
      }
    }
    if (action === "toggle-tree") {
      const details = button.closest("details");
      if (details) details.open = !details.open;
    }
    if (action === "submit-form") {
      event.preventDefault();
      void submitForm(root, button, opts, s);
    }
    // A plugin macro, either as the action itself ($MA,...,ACTION="name"$) or
    // as a left-click hook (LC=).
    const named = (action && !BUILTIN_ACTIONS.has(action) ? action : null) || button.getAttribute("data-dolpress-lc");
    if (named) runMacro(named, button);
    if (button.hasAttribute("data-dolpress-close")) closeEnclosing(button);
  });

  // RC= right-click hook. The browser menu is only suppressed when one exists.
  root.addEventListener("contextmenu", (event) => {
    const button = (event.target as HTMLElement).closest<HTMLElement>("[data-dolpress-rc]");
    const name = button?.getAttribute("data-dolpress-rc");
    if (!button || !name || !opts.macroUrl || !opts.postId) return;
    event.preventDefault();
    runMacro(name, button);
  });

  root.addEventListener("submit", (event) => {
    const formEl = event.target;
    if (!(formEl instanceof HTMLFormElement) || !formEl.classList.contains("dolpress-form")) return;
    event.preventDefault();
    void submitForm(root, event.submitter || formEl, opts, s);
  });

  // "Saved." stops being true as soon as a field changes.
  root.addEventListener("input", () => {
    root.querySelectorAll(".dolpress-status").forEach((el) => (el.textContent = ""));
  });
}

/**
 * Saves the document's own fields. They are found by their form attribute, not
 * through a <form>: the editor preview sits inside WordPress's post form, where
 * browsers drop nested forms and would hand over the whole post form instead.
 */
async function submitForm(root: HTMLElement, control: HTMLElement, { postId, formUrl }: ActionOptions, s: ActionStrings) {
  if (!postId || !formUrl) return;
  const values: Record<string, string> = {};
  root.querySelectorAll<HTMLInputElement>(`:is(input, select, textarea)[form="dolpress-form-${postId}"]`).forEach((el) => {
    if (!el.name || el.disabled || (el.type === "radio" && !el.checked)) return;
    values[el.name] = el.type === "checkbox" ? String(Number(el.checked)) : el.value;
  });
  try {
    const { saved } = (await postJson(formUrl, { postId, values })) as { saved: string[] };
    // The server skips fields this user may not change.
    report(control, saved.length < Object.keys(values).length ? s.saveFailed : s.saved);
  } catch {
    report(control, s.saveFailed);
  }
}

let playing: { button: HTMLElement; stop: () => void } | null = null;

function playSong(notes: string, button: HTMLElement, s: ActionStrings): void {
  // Pressing the button again stops the song (WCAG 1.4.2).
  const again = playing?.button === button;
  playing?.stop();
  if (again) return report(button, s.stopped);

  const ctx = audioContext();
  if (!ctx) return;
  const output = ctx.createGain();
  output.gain.value = 0.08;
  output.connect(ctx.destination);
  const start = ctx.currentTime;
  let t = start;
  let played = 0;
  for (const note of parseSong(notes)) {
    if (note.freq !== null) {
      ++played;
      const osc = ctx.createOscillator();
      osc.frequency.value = note.freq;
      osc.connect(output);
      osc.start(t);
      osc.stop(t + note.seconds * (note.tie ? 1 : SONG_STACCATO));
    }
    t += note.seconds;
  }
  if (!played) return report(button, s.noNotes);

  const stop = () => {
    window.clearTimeout(timer);
    output.disconnect();
    button.setAttribute("aria-pressed", "false");
    playing = null;
  };
  const timer = window.setTimeout(() => {
    stop();
    report(button, "");
  }, (t - start) * 1000);
  button.setAttribute("aria-pressed", "true");
  playing = { button, stop };
  report(button, s.playing);
}
