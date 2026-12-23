import { bindDocumentActions, type ActionStrings } from "../runtime/actions";
import { buildCommand, fieldsOf, matching, type Command, type FormField } from "./palette";

type Boot = {
  postId: number;
  source: string;
  modifiedGmt: string;
  mode: "source" | "rendered" | "split";
  commands: Command[];
  rest: { root: string; nonce: string; preview: string; schema: string; post: string; current: string; autosave: string; form?: string; bins?: string; macro?: string };
  binNums?: number[];
  autosavePost?: boolean;
  /** WordPress encodes "&", "<" and ">" in what this user saves. */
  encoded?: boolean;
  autoDraft: boolean;
  safeModeUrl: string;
  previewUrl: string;
  workerUrl: string;
  capabilities: { edit: boolean; publish: boolean };
  settings: { strictDiagnostics: boolean; maxSourceBytes: number; maxTokenCount: number; maxCommandCount: number; maxNestingDepth: number };
  strings: Record<string, string>;
  runtimeStrings: ActionStrings;
};

type Diag = { severity: string; code: string; message: string; line: number; column: number };
type Bin = { num: number; tag: string; data: string };
type PostRes = { modified_gmt?: string; content?: { raw?: string }; title?: { raw?: string } };

declare global {
  interface Window {
    dolpressEditor?: Boot;
    wp?: { apiFetch: (args: Record<string, unknown>) => Promise<unknown> };
  }
}

const byId = <T extends HTMLElement = HTMLInputElement>(id: string) => document.getElementById(id) as T | null;
const on = <K extends keyof HTMLElementEventMap>(target: HTMLElement | null, type: K, run: (event: HTMLElementEventMap[K]) => void) =>
  target?.addEventListener(type, run);
const boot = window.dolpressEditor;
const root = byId("dolpress-editor-root");
const fallback = byId<HTMLTextAreaElement>("content");

if (!boot || !root) {
  // Editor assets loaded on a non-DolPress screen.
} else {
  void startEditor(boot, root, fallback);
}

async function startEditor(boot: Boot, root: HTMLElement, fallback: HTMLTextAreaElement | null) {
  const S = boot.strings;
  const t = (key: string) => S[key] ?? key;
  const h = (key: string) => esc(t(key));
  const q = <T extends HTMLElement = HTMLElement>(selector: string) => root.querySelector(selector) as T;
  // sprintf-style %s / %d / %1$s placeholders, as used by the PHP translations.
  const fmt = (key: string, ...args: Array<string | number>) => {
    let i = 0;
    return t(key).replace(/%(?:(\d+)\$)?[sd]/g, (_m, n?: string) => String(args[n ? Number(n) - 1 : i++] ?? ""));
  };
  // Async, so that a missing wp.apiFetch is a failed request like any other.
  const api = async (args: Record<string, unknown>) => (window.wp as NonNullable<Window["wp"]>).apiFetch(args);
  const post = (url: string | undefined, data: Record<string, unknown>) => api({ url, method: "POST", data });
  let source = boot.source;
  let savedSource = source;
  let mode = boot.mode;
  let saveState = "saved";
  // Sprite bins inserted since the last save. They are sent to the preview but
  // only stored by a real save, so a published post's live meta never changes early.
  let pendingBins: Bin[] = [];
  const binNums = new Set(boot.binNums || []);
  let conflict: PostRes | null = null;
  // When the form was sent, and whether the browser is about to leave for it.
  let sentAt = 0;
  let leaving = false;
  /** What an explicit save that has not succeeded yet was asked to store. */
  let asked: string | undefined;
  let retryIn = 15000;
  let running: Promise<void> | undefined;
  let waiting = false;
  let pressed: HTMLElement | null = null;
  let previewed = source;
  let diagnostics: Diag[] = [];
  let cursor = { line: 1, column: 1 };
  let parseId = 0;
  let autosaveTimer = 0;
  let previewTimer = 0;
  let renderTimer = 0;
  let previewRequest = 0;
  let previewSource = "";
  let previewHtml = "";
  let modalOpener: HTMLElement | null = null;
  let lastErrorCount = 0;
  let shownDiags = "";
  let previewDiags = false;

  const tab = (name: string) =>
    `<button type="button" role="tab" id="dp-tab-${name}" data-mode="${name}" aria-selected="false" aria-controls="dp-workspace">${h(name)}</button>`;
  const button = (attrs: string, key: string) => `<button type="button" ${attrs}>${h(key)}</button>`;

  root.innerHTML = `
<div class="dp-shell">
 <div class="dp-toolbar">
  <div class="dp-modes" role="tablist" aria-label="${h("editorView")}">${tab("source")}${tab("rendered")}${tab("split")}</div>
  <div class="dp-inserts" role="group" aria-label="${h("insert")}">
   ${button('data-action="palette" aria-haspopup="dialog" title="Ctrl+L / ⌘L"', "palette")}
   ${button('data-action="insert-tree"', "tree")}
   ${button('data-action="insert-field"', "field")}
   ${button('data-action="insert-sprite"', "sprite")}
  </div>
  ${boot.safeModeUrl ? `<a class="dp-safe" href="${esc(boot.safeModeUrl)}">${h("recovery")}</a>` : ""}
 </div>
 <div class="dp-conflict" role="group" aria-labelledby="dp-conflict-msg" hidden>
  <p id="dp-conflict-msg" tabindex="-1">${h("conflictNotice")}</p>
  ${button('data-conflict="load"', "loadLatest")}
  ${button('data-conflict="mine"', "saveMine")}
 </div>
 <div class="dp-recover" hidden>
  <label for="dp-recover-text">${h("recoveryText")}</label>
  <textarea id="dp-recover-text" readonly spellcheck="false"></textarea>
  ${button('data-recover="copy"', "copyText")}
  ${button('data-recover="dismiss"', "dismiss")}
 </div>
 <div class="dp-workspace" id="dp-workspace" role="tabpanel">
  <textarea id="dolpress-source" class="dp-source" spellcheck="false" aria-label="${h("source")}"></textarea>
  <div class="dp-rendered" role="region" tabindex="0" aria-label="${h("rendered")}"></div>
 </div>
 <div class="dp-status" role="group" aria-label="${h("status")}">
  ${["mode", "cursor", "save", "parse", "size"].map((key) => `<span data-stat="${key}"></span>`).join("")}
 </div>
 <div class="dp-diags" role="region" aria-label="${h("diagnostics")}" hidden></div>
</div>
<div class="dp-modal" hidden>
 <div class="dp-modal__panel" role="dialog" aria-modal="true" aria-labelledby="dp-palette-title">
  <h2 id="dp-palette-title">${h("palette")}</h2>
  <input id="dp-command-search" type="text" class="dp-search" role="combobox" aria-expanded="true" aria-autocomplete="list" aria-controls="dp-cmd-list" aria-label="${h("searchCommands")}" placeholder="${h("searchCommands")}" autocomplete="off" spellcheck="false" />
  <div class="dp-modal__body">
   <div class="dp-cmd-list" id="dp-cmd-list" role="listbox" tabindex="-1" aria-label="${h("commands")}"></div>
   <p class="dp-empty" role="status"></p>
   <div class="dp-cmd-form"></div>
  </div>
  <pre class="dp-preview-src"></pre>
  <div class="dp-modal__actions">
   ${button("data-insert", "insert")}
   ${button("data-cancel", "cancel")}
  </div>
 </div>
</div>
<div class="dp-live screen-reader-text" role="status"></div>
  `;

  const sourceEl = q<HTMLTextAreaElement>(".dp-source");
  const renderedEl = q(".dp-rendered");
  const shell = q(".dp-shell");
  const diagsEl = q(".dp-diags");
  const live = q(".dp-live");
  const modal = q(".dp-modal");
  const search = q<HTMLInputElement>(".dp-search");
  const list = q(".dp-cmd-list");
  const form = q(".dp-cmd-form");
  const previewSrc = q(".dp-preview-src");
  const conflictEl = q(".dp-conflict");
  const recoverEl = q(".dp-recover");
  const recoverText = q<HTMLTextAreaElement>("#dp-recover-text");
  const binsField = byId("dolpress-pending-bins");
  sourceEl.value = source;
  const known = boot.commands.map((c) => c.code);
  // Check against the same limits the server enforces.
  const limits = {
    maxBytes: boot.settings.maxSourceBytes,
    maxTokens: boot.settings.maxTokenCount,
    maxCommands: boot.settings.maxCommandCount,
    maxNest: boot.settings.maxNestingDepth,
  };

  let worker: Worker | null = null;
  try {
    worker = new Worker(boot.workerUrl);
  } catch {
    // Blocked, for example when plugin files come from a CDN on another origin.
    // The preview still reports problems.
  }
  worker?.addEventListener("message", (event: MessageEvent<{ id: number; result: { diagnostics: Diag[] } }>) => {
    if (event.data.id !== parseId) return;
    // The preview checks more than the parser does; do not replace its list
    // with a shorter one while it is on screen.
    if (mode === "source" || !previewDiags) showDiags(event.data.result.diagnostics);
  });

  const announce = (text: string) => {
    live.textContent = "";
    setTimeout(() => {
      live.textContent = text;
    }, 30);
  };

  const errorCount = () => diagnostics.filter((d) => d.severity === "error").length;

  const showDiags = (next: Diag[]) => {
    diagnostics = next;
    renderStatus();
    const html = diagnostics
      .slice(0, 20)
      .map(
        (d) =>
          `<button type="button" class="dp-diag dp-diag--${esc(d.severity)}" data-line="${Number(d.line)}" data-column="${Number(d.column)}">${esc(fmt("diagnostic", t(d.severity), d.code, d.line, d.column, d.message))}</button>`
      )
      .join("");
    // Rebuilding an unchanged list would drop keyboard focus from it.
    if (html !== shownDiags) {
      shownDiags = diagsEl.innerHTML = html;
      diagsEl.hidden = !html;
    }
    const errors = errorCount();
    if (errors === lastErrorCount) return;
    lastErrorCount = errors;
    announce(errors ? fmt("errorCount", errors) : t("parseOk"));
  };

  const setMode = (next: Boot["mode"], persist = true) => {
    mode = next;
    shell.setAttribute("data-mode", mode);
    q("#dp-workspace").setAttribute("aria-labelledby", `dp-tab-${mode}`);
    root.querySelectorAll<HTMLElement>(".dp-modes [role=tab]").forEach((btn) => {
      const active = btn.dataset.mode === mode;
      btn.classList.toggle("is-active", active);
      btn.setAttribute("aria-selected", active ? "true" : "false");
      btn.tabIndex = active ? 0 : -1;
    });
    if (persist) void api({ path: "/dolpress/v1/mode", method: "POST", data: { mode } }).catch(() => undefined);
    if (mode !== "source") void refreshPreview(persist);
    renderStatus();
  };

  const syncFallback = () => {
    if (fallback) fallback.value = source;
    // Assigning .value clears the native undo stack; only do it when it differs.
    if (sourceEl.value !== source) sourceEl.value = source;
  };

  // Keeps the native undo stack: execCommand("insertText") is an undoable edit
  // and fires "input" itself; setRangeText is the fallback where unsupported.
  const insertAtCursor = (snippet: string) => {
    const start = sourceEl.selectionStart ?? source.length;
    const end = sourceEl.selectionEnd ?? start;
    const before = sourceEl.value;
    sourceEl.focus();
    sourceEl.setSelectionRange(start, end);
    let done = false;
    try {
      done = document.activeElement === sourceEl && document.execCommand("insertText", false, snippet);
    } catch {
      done = false;
    }
    if (!done || sourceEl.value === before) {
      sourceEl.setRangeText(snippet, start, end, "end");
      sourceEl.dispatchEvent(new Event("input"));
    }
  };

  // Saving here must cover the title: the status says "Saved" for the post.
  const titleEl = byId("title");
  const title = () => titleEl?.value ?? "";
  let savedTitle = title();
  const isDirty = () => source !== savedSource || title() !== savedTitle || pendingBins.length > 0;
  const same = (text: string) => (boot.encoded ? plain : lf)(text);
  // As the title box shows it.
  const titleOf = (post: PostRes) => plain(post.title?.raw ?? savedTitle);
  // Shows a title someone else saved. Sending the old one would undo it.
  const takeTitle = (post: PostRes) => {
    if (titleEl) titleEl.value = savedTitle = titleOf(post);
  };

  const syncBins = () => {
    if (binsField) binsField.value = pendingBins.length ? JSON.stringify(pendingBins) : "";
  };

  const dropSent = (sent: Bin[]) => {
    sent.forEach((bin) => binNums.add(bin.num));
    pendingBins = pendingBins.filter((bin) => !sent.includes(bin));
    syncBins();
  };

  const scheduleParse = () => {
    clearTimeout(previewTimer);
    previewTimer = setTimeout(() => {
      parseId += 1;
      worker?.postMessage({ id: parseId, source, known, limits });
    }, 180);
    if (mode !== "source" && source !== previewSource) {
      clearTimeout(renderTimer);
      renderTimer = setTimeout(() => void refreshPreview(), 800);
    }
  };

  // Typing refreshes the preview often, so only a chosen view is announced.
  const refreshPreview = async (chosen = false) => {
    const request = ++previewRequest;
    previewSource = source;
    try {
      const res = (await post(boot.rest.preview, { postId: boot.postId, source, bins: pendingBins })) as { html?: string; diagnostics?: Diag[] };
      if (request !== previewRequest) return;
      // Redrawing an unchanged preview would reset its fields and focus.
      if (res?.html && res.html !== previewHtml) {
        renderedEl.innerHTML = previewHtml = res.html;
        // Controls would join WordPress's post form around the editor, where
        // an empty required field blocks Update. Point them at no form.
        renderedEl.querySelectorAll(":is(button, input, select, textarea):not([form])").forEach((el) => el.setAttribute("form", "dp-none"));
      }
      if (res?.diagnostics) {
        previewDiags = true;
        showDiags(res.diagnostics);
      }
      if (chosen) announce(t("previewUpdated"));
    } catch (error) {
      if (request !== previewRequest) return;
      if ((error as { code?: string })?.code === "dolpress_rate_limited") {
        // Keep the last good preview and try again shortly.
        clearTimeout(renderTimer);
        renderTimer = setTimeout(() => void refreshPreview(), 5000);
        return;
      }
      previewDiags = false;
      previewHtml = "";
      renderedEl.innerHTML = boot.safeModeUrl
        ? `<p class="dp-error">${h("previewHelp")}</p><p><a href="${esc(boot.safeModeUrl)}">${h("recovery")}</a></p>`
        : `<p class="dp-error">${h("previewHelpNoAdmin")}</p>`;
      announce(t("previewFailed"));
    }
  };

  const showConflict = (server: PostRes, focus = true) => {
    conflict = server;
    saveState = "conflict";
    conflictEl.hidden = false;
    renderStatus();
    // An autosave must not pull focus away from typing; announce only.
    if (focus) (conflictEl.querySelector("p") as HTMLElement).focus();
    announce(t("conflictNotice"));
  };

  const text = () => title() + source;
  const saveIn = (ms: number) => {
    clearTimeout(autosaveTimer);
    // Only exactly what the author wanted to save goes live by itself.
    autosaveTimer = setTimeout(() => save(text() !== asked, false, true), ms);
  };
  // The form that is on its way holds everything. A save beside it would still
  // see the draft, and could undo Publish. After this long it was stopped.
  const submitting = () => Date.now() - sentAt < 30000;

  /** `timed`: nobody asked for it just now. */
  const save = (asAutosave = false, force = false, timed = false) => {
    const run: Promise<void> = send(asAutosave, force, timed).then(() => {
      if (running === run) running = undefined;
    });
    running = run;
  };

  const send = async (asAutosave: boolean, force: boolean, timed: boolean) => {
    if (!boot.capabilities.edit) return;
    const late = submitting();
    if (timed && late) return saveIn(5000);
    clearTimeout(autosaveTimer); // This save covers it.
    // While a conflict is open nothing is sent until the author picks a way out.
    if (conflict && !force) {
      if (!asAutosave) showConflict(conflict);
      return;
    }
    const retry = timed && saveState === "saveError";
    asked = asAutosave ? undefined : text();
    saveState = "saving";
    renderStatus();
    try {
      if (!force) {
        const current = (await api({ url: boot.rest.current })) as PostRes;
        if (current?.modified_gmt && current.modified_gmt !== boot.modifiedGmt) {
          const theirs = titleOf(current);
          const retitled = title() !== savedTitle;
          if (![source, savedSource, previewed].some((text) => same(text) === same(current.content?.raw ?? "")) || (retitled && theirs !== savedTitle && theirs !== title())) {
            showConflict(current, !timed);
            return;
          }
          if (!retitled) takeTitle(current);
        }
        if (submitting() && !late) return saveIn(5000);
      }
      const sentSource = source;
      const sentTitle = title();
      const data: Record<string, unknown> = { content: sentSource };
      // An autosave revision replaces every field when it is restored.
      const revision = asAutosave && !boot.autosavePost;
      // Until its first save a post is called "Auto Draft".
      if (titleEl && (revision || boot.autoDraft || sentTitle !== savedTitle)) data.title = sentTitle;
      if (revision) data.excerpt = byId("excerpt")?.value;
      const stored = (saved: PostRes) => {
        if (saved?.modified_gmt) boot.modifiedGmt = saved.modified_gmt;
        savedSource = previewed = sentSource;
        savedTitle = sentTitle;
        boot.autoDraft = false;
      };
      const sent = pendingBins.slice();
      if (asAutosave) {
        // Draft autosaves overwrite the post itself, so its bins may be stored
        // too (before the content, which refers to them). Any other autosave
        // only writes an autosave revision: bins stay pending.
        if (boot.autosavePost && sent.length && boot.rest.bins) {
          await post(boot.rest.bins, { postId: boot.postId, bins: sent, merge: true });
          dropSent(sent);
        }
        const saved = (await post(boot.rest.autosave, data)) as PostRes;
        if (boot.autosavePost) stored(saved);
      } else {
        // The bins REST field is stored in the same request, before core saves
        // the revision.
        data.dolpress_bins = sent;
        const saved = (await post(boot.rest.post, data)) as PostRes;
        stored(saved);
        dropSent(sent);
        announce(t("savedNotice"));
      }
      asked = undefined;
      retryIn = 15000;
      saveState = source !== sentSource || title() !== sentTitle ? "unsaved" : asAutosave ? "autosaved" : "saved";
    } catch {
      saveState = "saveError";
      if (!retry) announce(t("saveFailed"));
      // The connection or the session can come back without more typing.
      saveIn(retryIn);
      retryIn = Math.min(retryIn * 2, 300000);
    }
    renderStatus();
  };

  // "Strict publishing diagnostics": ask before a manual save or publish
  // while the document has structural errors. Autosaves are never blocked.
  const confirmStrict = (): boolean => {
    const errors = boot.settings.strictDiagnostics ? errorCount() : 0;
    return !errors || confirm(fmt("strictConfirm", errors));
  };

  const loadLatest = async () => {
    try {
      const latest = (await api({ url: boot.rest.current })) as PostRes;
      const raw = latest?.content?.raw;
      if (typeof raw !== "string") throw new Error("no content");
      recoverText.value = (title() !== savedTitle ? `${title()}\n\n` : "") + source;
      takeTitle(latest);
      recoverEl.hidden = false;
      conflict = null;
      conflictEl.hidden = true;
      source = savedSource = previewed = raw;
      if (latest.modified_gmt) boot.modifiedGmt = latest.modified_gmt;
      syncFallback();
      saveState = pendingBins.length ? "unsaved" : "saved";
      scheduleParse();
      renderStatus();
      recoverText.focus();
      announce(t("loadedLatest"));
    } catch {
      announce(t("loadFailed"));
    }
  };

  on(conflictEl, "click", (event) => {
    const action = (event.target as HTMLElement).closest<HTMLElement>("[data-conflict]")?.dataset.conflict;
    if ("load" === action) void loadLatest();
    if ("mine" === action && conflict) {
      if (conflict.modified_gmt) boot.modifiedGmt = conflict.modified_gmt;
      if (title() === savedTitle) takeTitle(conflict);
      conflict = null;
      conflictEl.hidden = true;
      sourceEl.focus();
      void save(false, true);
    }
  });

  on(recoverEl, "click", (event) => {
    const action = (event.target as HTMLElement).closest<HTMLElement>("[data-recover]")?.dataset.recover;
    if ("copy" === action) {
      const failed = () => {
        recoverText.select();
        announce(t("copyFailed"));
      };
      if (navigator.clipboard) navigator.clipboard.writeText(recoverText.value).then(() => announce(t("copied")), failed);
      else failed();
    }
    if ("dismiss" === action) {
      recoverEl.hidden = true;
      recoverText.value = "";
      sourceEl.focus();
    }
  });

  const renderStatus = () => {
    const set = (key: string, text: string) => {
      q(`[data-stat="${key}"]`).textContent = text;
    };
    set("mode", t(mode));
    set("cursor", fmt("cursor", cursor.line, cursor.column));
    set("save", t(saveState));
    set("parse", t(errorCount() ? "parseErrors" : "parseOk"));
    set("size", fmt("size", new Blob([source]).size));
  };

  on(diagsEl, "click", (event) => {
    const item = (event.target as HTMLElement).closest<HTMLElement>("[data-line]");
    if (!item) return;
    if (mode === "rendered") setMode("source");
    // Not `source`: until the first edit it can hold CRLF, the textarea never does.
    const before = sourceEl.value.split("\n").slice(0, Number(item.dataset.line) - 1);
    const at = before.join("\n").length + (before.length ? 1 : 0) + Number(item.dataset.column) - 1;
    sourceEl.setSelectionRange(at, at);
    sourceEl.focus();
    trackCursor();
  });

  const changed = () => {
    if (!conflict) {
      saveState = "unsaved";
      saveIn(2500);
    }
    renderStatus();
  };
  on(titleEl, "input", changed);
  on(sourceEl, "input", () => {
    source = sourceEl.value;
    syncFallback();
    scheduleParse();
    changed();
  });

  // WordPress saves a draft itself to preview it.
  on(byId("post-preview"), "click", () => {
    syncFallback();
    previewed = source;
  });

  // DolPress owns the leave warning (core autosave.js is dequeued on this screen).
  addEventListener("beforeunload", (event: BeforeUnloadEvent) => {
    if (leaving || !isDirty()) {
      leaving = false;
      return;
    }
    event.preventDefault();
    event.returnValue = "";
  });

  // Native Publish / Update / Save Draft: the form carries #content and the
  // pending bins field, so leaving is expected. Preview submits open a new tab.
  const postForm = byId<HTMLFormElement>("post");
  on(postForm, "submit", (event) => {
    const publish = event.submitter as HTMLInputElement | null;
    const preview = byId("wp-preview")?.value === "dopreview";
    // A save still on its way could undo Publish, so submit after it. One that
    // hangs must not block the author, and the last button pressed counts.
    if (running && !preview) {
      event.preventDefault();
      pressed = publish;
      sentAt = Date.now(); // Nor may another save start meanwhile.
      saveIn(5000);
      if (waiting) return;
      waiting = true;
      void Promise.race([running, new Promise((resolve) => setTimeout(resolve, 5000))]).then(() => {
        waiting = false;
        running = undefined;
        if (!conflict) postForm?.requestSubmit(pressed);
      });
      return;
    }
    // Only Publish/Update; "Save Draft" and "Preview" stay unblocked.
    if (publish?.id === "publish" && !confirmStrict()) {
      event.preventDefault();
      sentAt = 0;
      // Core disables the button and shows a spinner on submit; undo that.
      setTimeout(() => {
        document.querySelector("#publishing-action .spinner")?.classList.remove("is-active");
        publish.disabled = false;
        publish.classList.remove("disabled");
      });
      return;
    }
    syncFallback();
    syncBins();
    if (preview) return;
    sentAt = Date.now();
    leaving = true;
    setTimeout(() => {
      if (event.defaultPrevented) {
        sentAt = 0;
        leaving = false;
      }
      if (isDirty()) saveIn(5000);
    });
  });

  const trackCursor = () => {
    const lines = sourceEl.value.slice(0, sourceEl.selectionStart).split("\n");
    cursor = { line: lines.length, column: (lines[lines.length - 1] || "").length + 1 };
    renderStatus();
  };
  on(sourceEl, "keyup", trackCursor);
  on(sourceEl, "click", trackCursor);

  root.querySelectorAll<HTMLElement>(".dp-modes [data-mode]").forEach((btn) => {
    on(btn, "click", () => setMode((btn.dataset.mode as Boot["mode"]) || "source"));
  });

  on(q(".dp-modes"), "keydown", (event) => {
    const tabs = Array.from(root.querySelectorAll<HTMLElement>(".dp-modes [role=tab]"));
    const current = tabs.indexOf(event.target as HTMLElement);
    const last = tabs.length - 1;
    const next = { ArrowLeft: current ? current - 1 : last, ArrowRight: current === last ? 0 : current + 1, Home: 0, End: last }[event.key];
    if (next === undefined) return;
    event.preventDefault();
    tabs[next]?.focus();
    setMode((tabs[next]?.dataset.mode as Boot["mode"]) || "source");
  });

  on(q("[data-action=palette]"), "click", () => openPalette());
  on(q("[data-action=insert-tree]"), "click", () => insertAtCursor('$TR,"Branch"$\n$ID,2$\n\n$ID,-2$\n'));
  on(q("[data-action=insert-field]"), "click", () => insertAtCursor('$DA,KEY="subtitle"$\n'));
  on(q("[data-action=insert-sprite]"), "click", () => {
    // Next free bin number: above stored, pending and any BI= already in the source.
    let num = 0;
    binNums.forEach((n) => (num = Math.max(num, n)));
    pendingBins.forEach((bin) => (num = Math.max(num, bin.num)));
    for (const m of source.matchAll(/\bBI=(\d+)/g)) num = Math.max(num, Number(m[1]));
    if (++num > 999) {
      announce(t("binsFull"));
      return;
    }
    pendingBins.push({ num, tag: "line", data: btoa(JSON.stringify({ ops: [{ t: "line", x1: 0, y1: 0, x2: 40, y2: 24, c: 4 }] })) });
    syncBins();
    insertAtCursor(`$SP,BI=${num}$\n`);
    announce(t("spriteAdded"));
  });

  // Core's Preview button autosaves the current #content and opens the right
  // preview URL (with nonce); a plain link would show stale content.
  const openPreview = () => {
    syncFallback();
    syncBins();
    const core = byId("post-preview");
    if (core) core.click();
    else window.open(boot.previewUrl, "_blank", "noopener");
  };

  document.addEventListener("keydown", (event) => {
    const key = event.key.toLowerCase();
    const target = event.target instanceof HTMLElement ? event.target : null;
    // Shortcuts only apply when focus is inside the editor surface; otherwise
    // browser-native combos (Cmd+T new tab, Cmd+L address bar, Cmd+S save page) win.
    if (!target || (!target.closest(".dp-shell") && !target.closest(".dp-modal"))) return;
    if (event.metaKey || event.ctrlKey) {
      const run = {
        s: () => confirmStrict() && save(),
        t: () => setMode(mode === "source" ? "rendered" : "source"),
        l: openPalette,
        p: event.shiftKey ? openPreview : undefined,
      }[key];
      if (run) {
        event.preventDefault();
        void run();
      }
    }
    if (key === "escape" && !modal.hidden) {
      closePalette();
    }
  });

  let selectedCode = "";

  const openPalette = () => {
    modalOpener = document.activeElement instanceof HTMLElement ? document.activeElement : null;
    modal.hidden = false;
    shell.inert = true;
    search.value = "";
    renderList();
    search.focus();
  };

  const closePalette = () => {
    modal.hidden = true;
    shell.inert = false;
    form.innerHTML = "";
    (modalOpener || sourceEl).focus();
    modalOpener = null;
  };

  const currentCommand = () => boot.commands.find((c) => c.code === selectedCode);

  const snippet = () => {
    const cmd = currentCommand();
    if (!cmd) return "";
    const flags = Array.from(form.querySelectorAll<HTMLInputElement>("[data-flag]:checked"), (el) => el.value);
    return buildCommand(cmd, flags, (field) => form.querySelector<HTMLInputElement>(`[data-arg="${field.name}"]`)?.value || "");
  };

  const insertSelected = () => {
    const insert = snippet();
    if (!insert) return;
    const missing = form.querySelector<HTMLInputElement>("input:invalid, select:invalid");
    if (missing) {
      missing.focus();
      missing.reportValidity();
      return;
    }
    // Close first: the shell is inert while the palette is open, so the
    // source textarea cannot take focus for the undoable insert until then.
    closePalette();
    insertAtCursor(insert);
  };

  // Focus stays in the search box; aria-activedescendant names the choice.
  const select = (code: string) => {
    selectedCode = code;
    list.querySelectorAll<HTMLElement>("[data-code]").forEach((item) => {
      const active = item.dataset.code === code;
      item.setAttribute("aria-selected", String(active));
      if (active) item.scrollIntoView({ block: "nearest" });
    });
    search.setAttribute("aria-activedescendant", code && `dp-cmd-${code}`);
    renderForm();
  };

  const renderList = () => {
    const items = matching(boot.commands, search.value);
    list.innerHTML = items
      .map((c) => `<div role="option" class="dp-cmd" id="dp-cmd-${esc(c.code)}" data-code="${esc(c.code)}"><strong>${esc(c.code)}</strong> ${esc(c.label)}</div>`)
      .join("");
    list.hidden = !items.length;
    q(".dp-empty").textContent = items.length ? "" : t("noMatches");
    select(items[0]?.code || "");
  };

  const renderForm = () => {
    const cmd = currentCommand();
    const flags = (cmd?.schema.flags || [])
      .map((flag) => `<label><input type="checkbox" data-flag value="${esc(flag)}" /> ${esc(/^[+-]/.test(flag) ? flag : `+${flag}`)}</label>`)
      .join(" ");
    form.innerHTML = cmd
      ? `<p>${esc(cmd.help)}</p>${fieldsOf(cmd).map(fieldHtml).join("")}${flags && `<fieldset><legend>${h("flags")}</legend>${flags}</fieldset>`}${(cmd.examples || []).map((ex) => `<code>${esc(ex)}</code>`).join(" ")}`
      : "";
    previewSrc.textContent = snippet();
  };

  const fieldHtml = (field: FormField) => {
    const preset = String(field.default ?? "");
    const attrs = `data-arg="${esc(field.name)}"${field.required ? " required" : ""}`;
    const choices = field.choices || (field.type === "bool" ? ["true", "false"] : []);
    const range = (["min", "max"] as const).map((key) => (field[key] === undefined ? "" : ` ${key}="${field[key]}"`)).join("");
    const control = choices.length
      ? `<select ${attrs}>${preset ? "" : "<option></option>"}${choices.map((c) => `<option${c === preset ? " selected" : ""}>${esc(c)}</option>`).join("")}</select>`
      : `<input ${attrs} type="${field.type === "int" ? "number" : "text"}"${range} value="${esc(preset)}" />`;
    return `<label>${esc(field.name)}${field.required ? ` (${h("required")})` : ""} ${control}</label>`;
  };

  on(list, "mousedown", (event) => event.preventDefault());
  on(list, "click", (event) => {
    const code = (event.target as HTMLElement).closest<HTMLElement>("[data-code]")?.dataset.code;
    if (code) select(code);
  });
  on(list, "dblclick", insertSelected);
  on(search, "input", renderList);
  on(search, "keydown", (event) => {
    const step = { ArrowDown: 1, ArrowUp: -1 }[event.key];
    if (!step) return;
    event.preventDefault();
    const codes = Array.from(list.querySelectorAll<HTMLElement>("[data-code]"), (item) => item.dataset.code || "");
    select(codes[(codes.indexOf(selectedCode) + step + codes.length) % codes.length] || "");
  });
  on(form, "input", () => {
    previewSrc.textContent = snippet();
  });
  on(modal, "mousedown", (event) => {
    if (event.target === modal) closePalette();
  });
  on(modal, "keydown", (event) => {
    if (event.key === "Tab") {
      const focusable = Array.from(
        modal.querySelectorAll<HTMLElement>('button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), a[href]')
      ).filter((element) => element.offsetParent !== null);
      if (event.shiftKey) focusable.reverse();
      if (document.activeElement === focusable[focusable.length - 1]) {
        event.preventDefault();
        focusable[0].focus();
      }
      return;
    }
    if (event.key !== "Enter") return;
    const target = event.target as HTMLElement;
    if (target.closest("[data-cancel], textarea")) return;
    event.preventDefault();
    insertSelected();
  });
  on(q("[data-insert]"), "click", insertSelected);
  on(q("[data-cancel]"), "click", closePalette);

  bindDocumentActions(renderedEl, {
    toggleSource: () => setMode(mode === "source" ? "rendered" : "source"),
    preview: openPreview,
    postId: boot.postId,
    formUrl: boot.rest.form,
    macroUrl: boot.rest.macro,
    strings: boot.runtimeStrings,
  });

  setMode(mode, false); // Initial render: don't write the stored preference back on every load.
  syncFallback();
  scheduleParse();
  renderStatus();
}

/** Forms send CRLF line endings, a textarea gives LF. */
const lf = (text: string) => text.replace(/\r\n?/g, "\n");
/** As typed, before WordPress encoded these characters. In the HTML of $HC$ an encoded tag is something else. */
const plain = (text: string) =>
  lf(text).replace(/\$HC[^"$]*"[^"\\]*(?:\\.[^"\\]*)*|&(lt|gt|amp);/gis, (part, name) =>
    name ? { lt: "<", gt: ">", amp: "&" }[name as "lt"] || part : part.replace(/&amp;/g, "&")
  );

function esc(value: string): string {
  return value.replace(/[&<>"]/g, (char) => `&#${char.charCodeAt(0)};`);
}
