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

let liveRegion: HTMLElement | null = null;

function announceFront(text: string): void {
  if (!liveRegion || !liveRegion.isConnected) {
    liveRegion = document.createElement("div");
    liveRegion.className = "screen-reader-text dolpress-live";
    liveRegion.setAttribute("role", "status");
    liveRegion.setAttribute("aria-live", "polite");
    document.body.appendChild(liveRegion);
  }
  liveRegion.textContent = "";
  window.setTimeout(() => {
    if (liveRegion) liveRegion.textContent = text;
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

/** Screen-reader messages. Frontend.php localises them as dolpressFront.strings. */
export type ActionStrings = {
  saved: string;
  saveFailed: string;
  done: string;
  actionFailed: string;
  confirm: string;
  playing: string;
  noNotes: string;
};

const ENGLISH: ActionStrings = {
  saved: "Saved.",
  saveFailed: "Save failed.",
  done: "Done.",
  actionFailed: "Action failed.",
  confirm: "Continue?",
  playing: "Playing song.",
  noNotes: "Song has no playable notes.",
};

export type ActionOptions = {
  toggleSource?: () => void;
  postId?: number;
  formUrl?: string;
  macroUrl?: string;
  strings?: Partial<ActionStrings>;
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
  const front = (window as unknown as { dolpressFront?: { strings?: Partial<ActionStrings> } }).dolpressFront;
  const s: ActionStrings = { ...ENGLISH, ...front?.strings, ...opts.strings };
  const scrollBehavior = window.matchMedia("(prefers-reduced-motion: reduce)").matches ? "auto" : "smooth";

  // Plugin macros POST to the editor-only endpoint; the server re-checks the
  // allowlist. MU LE= travels as payload.value.
  const runMacro = (name: string, button: HTMLElement): void => {
    if (!opts.macroUrl || !opts.postId) return;
    const value = button.getAttribute("data-dolpress-le");
    const data: Record<string, unknown> = { postId: opts.postId, name };
    if (value !== null) data.payload = { value };
    postJson(opts.macroUrl, data)
      .then(() => announceFront(s.done))
      .catch(() => announceFront(s.actionFailed));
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
    if (action === "preview") window.open(window.location.href, "_blank", "noopener");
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
      const formEl = (button as HTMLButtonElement).form || button.closest("form");
      if (formEl instanceof HTMLFormElement) {
        event.preventDefault();
        void submitForm(formEl, opts.postId, opts.formUrl, s);
      }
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
    void submitForm(formEl, opts.postId, opts.formUrl, s);
  });
}

async function submitForm(formEl: HTMLFormElement, postId: number | undefined, formUrl: string | undefined, s: ActionStrings) {
  if (!postId || !formUrl) return;
  const values: Record<string, string> = {};
  // form.elements includes fields tied to the form with form="id" from outside
  // it, so the fields need not be nested inside the form element.
  const fields = new Set<Element>(Array.from(formEl.elements));
  formEl.closest(".dolpress-document")?.querySelectorAll(`[form="dolpress-form-${postId}"]`).forEach((el) => fields.add(el));
  for (const el of fields) {
    if (!(el instanceof HTMLInputElement || el instanceof HTMLSelectElement || el instanceof HTMLTextAreaElement)) continue;
    if (!el.name || el.disabled) continue;
    if (el instanceof HTMLInputElement && el.type === "checkbox") values[el.name] = el.checked ? "1" : "0";
    else if (el instanceof HTMLInputElement && el.type === "radio") {
      if (el.checked) values[el.name] = el.value;
    } else if (!(el instanceof HTMLInputElement && /^(submit|button|reset|file)$/.test(el.type))) values[el.name] = el.value;
  }
  try {
    await postJson(formUrl, { postId, values });
    announceFront(s.saved);
  } catch {
    announceFront(s.saveFailed);
  }
}

function flashButton(button: HTMLElement, seconds: number): void {
  button.classList.add("dolpress-playing");
  window.setTimeout(() => button.classList.remove("dolpress-playing"), Math.max(900, seconds * 1000));
}

function playSong(notes: string, button: HTMLElement, s: ActionStrings): void {
  const ctx = audioContext();
  if (!ctx) return;
  const song = parseSong(notes);
  let t = ctx.currentTime;
  let played = 0;
  for (const note of song) {
    if (note.freq !== null) {
      ++played;
      const osc = ctx.createOscillator();
      const gain = ctx.createGain();
      osc.frequency.value = note.freq;
      gain.gain.value = 0.08;
      osc.connect(gain);
      gain.connect(ctx.destination);
      osc.start(t);
      osc.stop(t + note.seconds * (note.tie ? 1 : SONG_STACCATO));
    }
    t += note.seconds;
  }
  flashButton(button, t - ctx.currentTime);
  announceFront(played > 0 ? s.playing : s.noNotes);
}
