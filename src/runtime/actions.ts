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

export function bindDocumentActions(
  root: HTMLElement,
  opts: { toggleSource?: () => void; postId?: number; formUrl?: string; macroUrl?: string }
): void {
  const scrollBehavior = window.matchMedia("(prefers-reduced-motion: reduce)").matches ? "auto" : "smooth";
  root.addEventListener("click", (event) => {
    const button = (event.target as HTMLElement).closest<HTMLElement>("[data-dolpress-action], [data-dolpress-song]");
    if (!button) return;
    const song = button.getAttribute("data-dolpress-song");
    if (song) {
      playSong(song, button);
      return;
    }
    if (button.hasAttribute("data-dolpress-confirm") && !window.confirm(button.textContent?.trim() || "Continue?")) {
      return;
    }
    const action = button.getAttribute("data-dolpress-action");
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
      if (href && /^(https?:|mailto:)/i.test(href)) window.location.href = href;
    }
    if (action === "toggle-tree") {
      const details = button.closest("details");
      if (details) details.open = !details.open;
    }
    if (action === "submit-form") {
      const formEl = button.closest("form");
      if (formEl instanceof HTMLFormElement) {
        event.preventDefault();
        void submitForm(formEl, opts.postId, opts.formUrl);
      }
    }
    // A plugin macro, either as the action itself ($MA,...,ACTION="name"$) or
    // as a left-click hook (LC=). The server checks the allowlist again.
    const named = (action && !BUILTIN_ACTIONS.has(action) ? action : null) || button.getAttribute("data-dolpress-lc");
    if (named && opts.macroUrl && opts.postId) {
      postJson(opts.macroUrl, { postId: opts.postId, name: named })
        .then(() => announceFront("Done."))
        .catch(() => announceFront("Action failed."));
    }
  });

  root.addEventListener("submit", (event) => {
    const formEl = event.target;
    if (!(formEl instanceof HTMLFormElement) || !formEl.classList.contains("dolpress-form")) return;
    event.preventDefault();
    void submitForm(formEl, opts.postId, opts.formUrl);
  });
}

async function submitForm(formEl: HTMLFormElement, postId?: number, formUrl?: string) {
  if (!postId || !formUrl) return;
  const values: Record<string, string> = {};
  new FormData(formEl).forEach((value, key) => {
    if (typeof value === "string") values[key] = value;
  });
  formEl.querySelectorAll<HTMLInputElement>('input[type="checkbox"]').forEach((el) => {
    values[el.name] = el.checked ? "1" : "0";
  });
  try {
    await postJson(formUrl, { postId, values });
    announceFront("Saved.");
  } catch {
    announceFront("Save failed.");
  }
}

function flashButton(button: HTMLElement): void {
  button.classList.add("dolpress-playing");
  window.setTimeout(() => button.classList.remove("dolpress-playing"), 900);
}

function playSong(notes: string, button: HTMLElement): void {
  const ctx = audioContext();
  if (!ctx) return;
  flashButton(button);
  const map: Record<string, number> = { C: 261.63, D: 293.66, E: 329.63, F: 349.23, G: 392.0, A: 440.0, B: 493.88 };
  let t = ctx.currentTime;
  let played = 0;
  for (const ch of notes.toUpperCase()) {
    const freq = map[ch];
    if (!freq) continue;
    ++played;
    const osc = ctx.createOscillator();
    const gain = ctx.createGain();
    osc.frequency.value = freq;
    gain.gain.value = 0.08;
    osc.connect(gain);
    gain.connect(ctx.destination);
    osc.start(t);
    osc.stop(t + 0.18);
    t += 0.2;
  }
  announceFront(played > 0 ? "Playing song." : "Song has no playable notes.");
}
