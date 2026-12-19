import { bindDocumentActions } from "../runtime/actions";

type Boot = {
  postId: number;
  source: string;
  modifiedGmt: string;
  mode: "source" | "rendered" | "split";
  commands: Array<{
    code: string;
    label: string;
    help: string;
    group: string;
    examples?: string[];
    schema: {
      flags?: string[];
      positional?: Array<{ name: string; type: string; required?: boolean; choices?: string[]; default?: unknown }>;
      named?: Array<{ name: string; type: string; required?: boolean; choices?: string[]; default?: unknown }>;
    };
  }>;
  rest: { root: string; nonce: string; preview: string; schema: string; post: string; current?: string; autosave: string; form?: string; bins?: string; macro?: string };
  binNums?: number[];
  autosavePost?: boolean;
  safeModeUrl: string;
  previewUrl: string;
  workerUrl: string;
  capabilities: { edit: boolean; publish: boolean };
  settings: { strictDiagnostics: boolean; maxSourceBytes: number; maxTokenCount?: number; maxCommandCount?: number; maxNestingDepth?: number };
  strings: Record<string, string>;
};

type Diag = { severity: string; code: string; message: string; line: number; column: number };
type Bin = { num: number; tag: string; data: string };
type PostRes = { modified_gmt?: string; content?: { raw?: string } };

declare global {
  interface Window {
    dolpressEditor?: Boot;
    wp?: { apiFetch: (args: Record<string, unknown>) => Promise<unknown> };
  }
}

const boot = window.dolpressEditor;
const root = document.getElementById("dolpress-editor-root");
const fallback = document.getElementById("content") as HTMLTextAreaElement | null;

if (!boot || !root) {
  // Editor assets loaded on a non-DolPress screen.
} else {
  void startEditor(boot, root, fallback);
}

async function startEditor(boot: Boot, root: HTMLElement, fallback: HTMLTextAreaElement | null) {
  const S = boot.strings;
  const t = (key: string) => S[key] ?? key;
  // sprintf-style %s / %d / %1$s placeholders, as used by the PHP translations.
  const fmt = (key: string, ...args: Array<string | number>) => {
    let i = 0;
    return t(key).replace(/%(?:(\d+)\$)?[sd]/g, (_m, n?: string) => String(args[n ? Number(n) - 1 : i++] ?? ""));
  };
  const api = (args: Record<string, unknown>) => (window.wp ? window.wp.apiFetch(args) : Promise.reject(new Error("apiFetch")));
  let source = boot.source;
  let savedSource = source;
  let mode = boot.mode;
  let saveState = "saved";
  // Sprite bins inserted since the last save. They are sent to the preview but
  // only stored by a real save, so a published post's live meta never changes early.
  let pendingBins: Bin[] = [];
  const binNums = new Set(boot.binNums || []);
  let conflict: PostRes | null = null;
  let submitting = false;
  let diagnostics: Diag[] = [];
  let cursor = { line: 1, column: 1 };
  let parseId = 0;
  let autosaveTimer = 0;
  let previewTimer = 0;
  let renderTimer = 0;
  let previewRequest = 0;
  let modalOpener: HTMLElement | null = null;
  let lastErrorCount = 0;
  let lastSaveAnnounced = "saved";

  root.innerHTML = `
    <div class="dp-shell">
      <div class="dp-toolbar">
        <div class="dp-modes" role="tablist" aria-label="${esc(t("editorView"))}">
          <button type="button" role="tab" id="dp-tab-source" data-mode="source" aria-selected="false" aria-controls="dp-workspace">${esc(boot.strings.source)}</button>
          <button type="button" role="tab" id="dp-tab-rendered" data-mode="rendered" aria-selected="false" aria-controls="dp-workspace">${esc(boot.strings.rendered)}</button>
          <button type="button" role="tab" id="dp-tab-split" data-mode="split" aria-selected="false" aria-controls="dp-workspace">${esc(boot.strings.split)}</button>
        </div>
        <button type="button" class="dp-palette-btn" data-action="palette">${esc(boot.strings.palette)}</button>
        <button type="button" data-action="insert-tree">${esc(t("tree"))}</button>
        <button type="button" data-action="insert-field">${esc(t("field"))}</button>
        <button type="button" data-action="insert-sprite">${esc(t("sprite"))}</button>
        ${boot.safeModeUrl ? `<a class="dp-safe" href="${esc(boot.safeModeUrl)}">${esc(boot.strings.recovery)}</a>` : ""}
      </div>
      <div class="dp-conflict" role="group" aria-labelledby="dp-conflict-msg" hidden>
        <p id="dp-conflict-msg" tabindex="-1">${esc(t("conflictNotice"))}</p>
        <button type="button" data-conflict="load">${esc(t("loadLatest"))}</button>
        <button type="button" data-conflict="mine">${esc(t("saveMine"))}</button>
      </div>
      <div class="dp-recover" hidden>
        <label for="dp-recover-text">${esc(t("recoveryText"))}</label>
        <textarea id="dp-recover-text" readonly spellcheck="false"></textarea>
        <button type="button" data-recover="copy">${esc(t("copyText"))}</button>
        <button type="button" data-recover="dismiss">${esc(t("dismiss"))}</button>
      </div>
      <div class="dp-workspace" id="dp-workspace">
        <label class="dp-source-wrap" for="dolpress-source">
          <span class="screen-reader-text">${esc(boot.strings.source)}</span>
          <textarea id="dolpress-source" class="dp-source" spellcheck="false" aria-label="${esc(boot.strings.source)}"></textarea>
        </label>
        <div class="dp-rendered" role="region" tabindex="0" aria-label="${esc(boot.strings.rendered)}"></div>
      </div>
      <div class="dp-status" role="status" aria-atomic="true" aria-label="${esc(t("status"))}">
        <span data-stat="mode"></span>
        <span data-stat="cursor"></span>
        <span data-stat="save"></span>
        <span data-stat="parse"></span>
        <span data-stat="size"></span>
      </div>
      <div class="dp-diags" role="region" aria-label="${esc(t("diagnostics"))}" aria-live="polite" aria-atomic="false" tabindex="0"></div>
      <div class="dp-live screen-reader-text" role="status" aria-live="polite"></div>
    </div>
    <div class="dp-modal" hidden>
      <div class="dp-modal__panel" role="dialog" aria-modal="true" aria-labelledby="dp-palette-title">
        <h2 id="dp-palette-title">${esc(boot.strings.palette)}</h2>
        <label class="screen-reader-text" for="dp-command-search">${esc(t("searchCommands"))}</label>
        <input id="dp-command-search" type="search" class="dp-search" placeholder="${esc(t("searchCommands"))}" autocomplete="off" />
        <div class="dp-cmd-list"></div>
        <div class="dp-cmd-form"></div>
        <pre class="dp-preview-src"></pre>
        <div class="dp-modal__actions">
          <button type="button" data-insert>${esc(t("insert"))}</button>
          <button type="button" data-cancel>${esc(t("cancel"))}</button>
        </div>
      </div>
    </div>
  `;

  const sourceEl = root.querySelector(".dp-source") as HTMLTextAreaElement;
  const renderedEl = root.querySelector(".dp-rendered") as HTMLElement;
  const modal = root.querySelector(".dp-modal") as HTMLElement;
  const search = root.querySelector(".dp-search") as HTMLInputElement;
  const list = root.querySelector(".dp-cmd-list") as HTMLElement;
  const form = root.querySelector(".dp-cmd-form") as HTMLElement;
  const previewSrc = root.querySelector(".dp-preview-src") as HTMLElement;
  const conflictEl = root.querySelector(".dp-conflict") as HTMLElement;
  const recoverEl = root.querySelector(".dp-recover") as HTMLElement;
  const recoverText = recoverEl.querySelector("textarea") as HTMLTextAreaElement;
  const binsField = document.getElementById("dolpress-pending-bins") as HTMLInputElement | null;
  sourceEl.value = source;
  const known = boot.commands.map((c) => c.code);
  // Check against the same limits the server enforces.
  const limits = {
    maxBytes: boot.settings.maxSourceBytes,
    ...(boot.settings.maxTokenCount ? { maxTokens: boot.settings.maxTokenCount } : {}),
    ...(boot.settings.maxCommandCount ? { maxCommands: boot.settings.maxCommandCount } : {}),
    ...(boot.settings.maxNestingDepth ? { maxNest: boot.settings.maxNestingDepth } : {}),
  };

  const worker = boot.workerUrl ? new Worker(boot.workerUrl) : null;
  worker?.addEventListener("message", (event: MessageEvent<{ id: number; result: { diagnostics: Diag[] } }>) => {
    if (event.data.id !== parseId) return;
    diagnostics = event.data.result.diagnostics;
    renderStatus();
    renderDiags();
    announceDiagChange();
  });

  const announce = (text: string) => {
    const live = root.querySelector(".dp-live");
    if (live) {
      live.textContent = "";
      window.setTimeout(() => {
        if (live) live.textContent = text;
      }, 30);
    }
  };

  const announceDiagChange = () => {
    const errors = diagnostics.filter((d) => d.severity === "error").length;
    if (errors === lastErrorCount) return;
    lastErrorCount = errors;
    announce(errors === 0 ? "No errors." : `${errors} ${errors === 1 ? "error" : "errors"} in document.`);
  };

  const setMode = (next: Boot["mode"], persist = true) => {
    mode = next;
    root.querySelector(".dp-shell")?.setAttribute("data-mode", mode);
    root.querySelectorAll<HTMLElement>(".dp-modes [role=tab]").forEach((btn) => {
      const active = btn.getAttribute("data-mode") === mode;
      btn.classList.toggle("is-active", active);
      btn.setAttribute("aria-selected", active ? "true" : "false");
      btn.tabIndex = active ? 0 : -1;
    });
    if (persist) void api({ path: "/dolpress/v1/mode", method: "POST", data: { mode } }).catch(() => undefined);
    if (mode !== "source") void refreshPreview();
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

  const isDirty = () => source !== savedSource || pendingBins.length > 0;

  const syncBins = () => {
    if (binsField) binsField.value = pendingBins.length ? JSON.stringify(pendingBins) : "";
  };

  const dropSent = (sent: Bin[]) => {
    sent.forEach((bin) => binNums.add(bin.num));
    pendingBins = pendingBins.filter((bin) => !sent.includes(bin));
    syncBins();
  };

  const scheduleParse = () => {
    window.clearTimeout(previewTimer);
    previewTimer = window.setTimeout(() => {
      parseId += 1;
      worker?.postMessage({ id: parseId, source, known, limits });
    }, 180);
    if (mode !== "source") {
      window.clearTimeout(renderTimer);
      renderTimer = window.setTimeout(() => void refreshPreview(), 800);
    }
  };

  const refreshPreview = async () => {
    const request = ++previewRequest;
    try {
      const res = (await api({
        url: boot.rest.preview,
        method: "POST",
        data: { postId: boot.postId, source, bins: pendingBins },
      })) as { html?: string; diagnostics?: Diag[] };
      if (request !== previewRequest) return;
      if (res?.html) renderedEl.innerHTML = res.html;
      if (res?.diagnostics) {
        diagnostics = res.diagnostics;
        renderDiags();
      }
      announce(t("previewUpdated"));
    } catch (error) {
      if (request !== previewRequest) return;
      if ((error as { code?: string })?.code === "dolpress_rate_limited") {
        // Keep the last good preview and try again shortly.
        window.clearTimeout(renderTimer);
        renderTimer = window.setTimeout(() => void refreshPreview(), 5000);
        return;
      }
      renderedEl.innerHTML = boot.safeModeUrl
        ? `<p class="dp-error">${esc(t("previewHelp"))}</p><p><a href="${esc(boot.safeModeUrl)}">${esc(t("recovery"))}</a></p>`
        : `<p class="dp-error">${esc(t("previewHelpNoAdmin"))}</p>`;
      announce(t("previewFailed"));
    }
  };

  const showConflict = (server: PostRes, focus = true) => {
    conflict = server;
    saveState = "conflict";
    window.clearTimeout(autosaveTimer);
    conflictEl.hidden = false;
    renderStatus();
    // An autosave must not pull focus away from typing; announce only.
    if (focus) (conflictEl.querySelector("p") as HTMLElement).focus();
    announce(t("conflictNotice"));
  };

  const save = async (asAutosave = false, force = false) => {
    if (!boot.capabilities.edit) return;
    // While a conflict is open nothing is sent until the author picks a way out.
    if (conflict && !force) {
      if (!asAutosave) showConflict(conflict);
      return;
    }
    const sentSource = source;
    saveState = "saving";
    renderStatus();
    try {
      if (!force) {
        const current = (await api({ url: boot.rest.current || boot.rest.post, method: "GET" })) as PostRes;
        if (current?.modified_gmt && current.modified_gmt !== boot.modifiedGmt && current.content?.raw !== source) {
          showConflict(current, !asAutosave);
          return;
        }
      }
      const sent = pendingBins.slice();
      if (asAutosave) {
        // Draft autosaves overwrite the post itself, so its bins may be stored
        // too (before the content, which refers to them). Any other autosave
        // only writes an autosave revision: bins stay pending.
        if (boot.autosavePost && sent.length && boot.rest.bins) {
          await api({ url: boot.rest.bins, method: "POST", data: { postId: boot.postId, bins: sent, merge: true } });
          dropSent(sent);
        }
        const saved = (await api({ url: boot.rest.autosave, method: "POST", data: { content: sentSource } })) as PostRes;
        if (boot.autosavePost) {
          if (saved?.modified_gmt) boot.modifiedGmt = saved.modified_gmt;
          savedSource = sentSource;
        }
      } else {
        // The bins REST field is stored in the same request, before core saves the revision.
        const data: Record<string, unknown> = { content: sentSource };
        if (sent.length) data.dolpress_bins = sent;
        const saved = (await api({ url: boot.rest.post, method: "POST", data })) as PostRes;
        if (saved?.modified_gmt) boot.modifiedGmt = saved.modified_gmt;
        dropSent(sent);
        savedSource = sentSource;
        announce(t("savedNotice"));
      }
      saveState = source !== sentSource ? "unsaved" : asAutosave ? "autosaved" : "saved";
    } catch {
      saveState = "saveError";
      announce(t("saveFailed"));
    }
    if (saveState === "saved" && lastSaveAnnounced !== "saved") announce("Saved.");
    lastSaveAnnounced = saveState;
    renderStatus();
  };

  // "Strict publishing diagnostics": ask before a manual save or publish
  // while the document has structural errors. Autosaves are never blocked.
  const confirmStrict = (): boolean => {
    if (!boot.settings.strictDiagnostics) return true;
    const errors = diagnostics.filter((d) => d.severity === "error").length;
    if (errors === 0) return true;
    const template = boot.strings.strictConfirm || "This document has %d structural error(s). Publish anyway?";
    return window.confirm(template.replace("%d", String(errors)));
  };

  document.getElementById("post")?.addEventListener("submit", (event) => {
    const submitter = (event as SubmitEvent).submitter;
    // Only Publish/Update; "Save Draft" and "Preview" stay unblocked.
    if (!submitter || submitter.id !== "publish") return;
    if (!confirmStrict()) {
      event.preventDefault();
      // Core disables the button and shows a spinner on submit; undo that.
      window.setTimeout(() => {
        document.querySelectorAll<HTMLElement>("#publishing-action .spinner").forEach((el) => el.classList.remove("is-active"));
        document.querySelectorAll<HTMLInputElement>("#publish").forEach((el) => {
          el.disabled = false;
          el.classList.remove("disabled");
        });
      }, 0);
    }
  });

  const loadLatest = async () => {
    try {
      const latest = (await api({ url: boot.rest.current || boot.rest.post, method: "GET" })) as PostRes;
      const raw = latest?.content?.raw;
      if (typeof raw !== "string") throw new Error("no content");
      recoverText.value = source;
      recoverEl.hidden = false;
      conflict = null;
      conflictEl.hidden = true;
      source = savedSource = raw;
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

  conflictEl.addEventListener("click", (event) => {
    const action = (event.target as HTMLElement).closest("[data-conflict]")?.getAttribute("data-conflict");
    if ("load" === action) void loadLatest();
    if ("mine" === action && conflict) {
      if (conflict.modified_gmt) boot.modifiedGmt = conflict.modified_gmt;
      conflict = null;
      conflictEl.hidden = true;
      sourceEl.focus();
      void save(false, true);
    }
  });

  recoverEl.addEventListener("click", (event) => {
    const action = (event.target as HTMLElement).closest("[data-recover]")?.getAttribute("data-recover");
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
      const el = root.querySelector(`[data-stat="${key}"]`);
      if (el) el.textContent = text;
    };
    set("mode", t(mode));
    set("cursor", fmt("cursor", cursor.line, cursor.column));
    set("save", t(saveState));
    set("parse", t(diagnostics.some((d) => d.severity === "error") ? "parseErrors" : "parseOk"));
    set("size", fmt("size", new Blob([source]).size));
  };

  const renderDiags = () => {
    const box = root.querySelector(".dp-diags");
    if (!box) return;
    box.innerHTML = diagnostics
      .slice(0, 20)
      .map((d) => `<div class="dp-diag dp-diag--${esc(d.severity)}">${esc(fmt("diagnostic", t(d.severity), d.code, d.line, d.column, d.message))}</div>`)
      .join("");
  };

  sourceEl.addEventListener("input", () => {
    source = sourceEl.value;
    syncFallback();
    scheduleParse();
    if (!conflict) {
      saveState = "unsaved";
      window.clearTimeout(autosaveTimer);
      autosaveTimer = window.setTimeout(() => void save(true), 2500);
    }
    renderStatus();
  });

  // DolPress owns the leave warning (core autosave.js is dequeued on this screen).
  window.addEventListener("beforeunload", (event) => {
    if (submitting || !isDirty()) return;
    event.preventDefault();
    event.returnValue = "";
  });

  // Native Publish / Update / Save Draft: the form carries #content and the
  // pending bins field, so leaving is expected. Preview submits open a new tab.
  const postForm = document.getElementById("post");
  postForm?.addEventListener("submit", (event) => {
    syncFallback();
    syncBins();
    if ((document.getElementById("wp-preview") as HTMLInputElement | null)?.value === "dopreview") return;
    submitting = true;
    window.clearTimeout(autosaveTimer);
    window.setTimeout(() => {
      if (event.defaultPrevented) submitting = false;
    }, 0);
  });

  sourceEl.addEventListener("keyup", () => {
    const before = sourceEl.value.slice(0, sourceEl.selectionStart);
    const lines = before.split(/\n/);
    cursor = { line: lines.length, column: (lines[lines.length - 1] || "").length + 1 };
    renderStatus();
  });

  root.querySelectorAll(".dp-modes [data-mode]").forEach((btn) => {
    btn.addEventListener("click", () => setMode((btn.getAttribute("data-mode") as Boot["mode"]) || "source"));
  });

  const modesEl = root.querySelector(".dp-modes");
  if (modesEl) {
    modesEl.addEventListener("keydown", (event) => {
      if (!("key" in event)) return;
      const key = (event as KeyboardEvent).key;
      if (key !== "ArrowLeft" && key !== "ArrowRight" && key !== "Home" && key !== "End") return;
      const tabs = Array.from(root.querySelectorAll<HTMLElement>(".dp-modes [role=tab]"));
      const current = tabs.indexOf(document.activeElement as HTMLElement);
      if (-1 === current) return;
      event.preventDefault();
      let next = current;
      if ("ArrowLeft" === key) next = (current + tabs.length - 1) % tabs.length;
      if ("ArrowRight" === key) next = (current + 1) % tabs.length;
      if ("Home" === key) next = 0;
      if ("End" === key) next = tabs.length - 1;
      tabs[next]?.focus();
      setMode((tabs[next]?.getAttribute("data-mode") as Boot["mode"]) || "source");
    });
  }

  root.querySelector("[data-action=palette]")?.addEventListener("click", () => openPalette());
  root.querySelector("[data-action=insert-tree]")?.addEventListener("click", () => insertAtCursor('$TR,"Branch"$\n$ID,2$\n\n$ID,-2$\n'));
  root.querySelector("[data-action=insert-field]")?.addEventListener("click", () => insertAtCursor('$DA,KEY="subtitle"$\n'));
  root.querySelector("[data-action=insert-sprite]")?.addEventListener("click", () => {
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

  document.addEventListener("keydown", (event) => {
    const meta = event.metaKey || event.ctrlKey;
    const target = event.target instanceof HTMLElement ? event.target : null;
    // Shortcuts only apply when focus is inside the editor surface; otherwise
    // browser-native combos (Cmd+T new tab, Cmd+L address bar, Cmd+S save page) win.
    if (!target || (!target.closest(".dp-shell") && !target.closest(".dp-modal"))) return;
    if (meta && "s" === event.key.toLowerCase()) {
      event.preventDefault();
      if (confirmStrict()) void save(false);
    }
    if (meta && "t" === event.key.toLowerCase()) {
      event.preventDefault();
      setMode(mode === "source" ? "rendered" : "source");
    }
    if (meta && "l" === event.key.toLowerCase()) {
      event.preventDefault();
      openPalette();
    }
    if (meta && event.shiftKey && event.key.toLowerCase() === "p") {
      event.preventDefault();
      // Core's Preview button autosaves the current #content and opens the
      // right preview URL (with nonce); a plain link would show stale content.
      syncFallback();
      syncBins();
      const button = document.getElementById("post-preview");
      if (button) button.click();
      else window.open(boot.previewUrl, "_blank", "noopener");
    }
    if (event.key === "Escape" && !modal.hidden) {
      closePalette();
    }
  });

  let selectedCode = boot.commands[0]?.code || "CR";

  const openPalette = () => {
    modalOpener = document.activeElement instanceof HTMLElement ? document.activeElement : null;
    modal.hidden = false;
    const shell = root.querySelector(".dp-shell") as HTMLElement | null;
    if (shell) shell.inert = true;
    search.value = "";
    renderList();
    search.focus();
  };

  const closePalette = () => {
    modal.hidden = true;
    const shell = root.querySelector(".dp-shell") as HTMLElement | null;
    if (shell) shell.inert = false;
    form.innerHTML = "";
    (modalOpener || sourceEl).focus();
    modalOpener = null;
  };

  const insertSelected = () => {
    const insert = snippet();
    // Close first: the shell is inert while the palette is open, so the
    // source textarea cannot take focus for the undoable insert until then.
    closePalette();
    insertAtCursor(insert);
  };

  const renderList = () => {
    const q = search.value.toLowerCase();
    const items = boot.commands.filter((c) => `${c.code} ${c.label} ${c.help}`.toLowerCase().includes(q));
    list.innerHTML = items
      .map(
        (c) =>
          `<button type="button" class="dp-cmd ${c.code === selectedCode ? "is-active" : ""}" aria-pressed="${c.code === selectedCode ? "true" : "false"}" data-code="${esc(c.code)}"><strong>${esc(c.code)}</strong> ${esc(c.label)}<span>${esc(c.help)}</span></button>`
      )
      .join("");
    renderForm();
  };

  const currentCommand = () => boot.commands.find((c) => c.code === selectedCode);

  const snippet = () => {
    const cmd = currentCommand();
    if (!cmd) return "";
    const flags = Array.from(form.querySelectorAll<HTMLInputElement>("[data-flag]"))
      .filter((el) => el.checked)
      .map((el) => "+" + el.value)
      .join("");
    const parts: string[] = [];
    form.querySelectorAll<HTMLInputElement | HTMLSelectElement>("[data-arg]").forEach((el) => {
      if (!el.value) return;
      const name = el.getAttribute("data-arg") || "";
      const positional = el.getAttribute("data-pos") === "1";
      const value = /^-?\d+(\.\d+)?$/.test(el.value) ? el.value : `"${el.value.replace(/"/g, '\\"')}"`;
      parts.push(positional ? value : `${name}=${value}`);
    });
    return `$${cmd.code}${flags}${parts.length ? "," + parts.join(",") : ""}$`;
  };

  const renderForm = () => {
    const cmd = currentCommand();
    if (!cmd) return;
    const flags = (cmd.schema.flags || [])
      .map((flag) => `<label><input type="checkbox" data-flag value="${esc(flag)}" /> +${esc(flag)}</label>`)
      .join("");
    const fields = [
      ...(cmd.schema.positional || []).map((field) => fieldHtml(field, true)),
      ...(cmd.schema.named || []).map((field) => fieldHtml(field, false)),
    ].join("");
    form.innerHTML = `${flags}${fields}<p>${esc(cmd.help)}</p>${(cmd.examples || []).map((ex) => `<code>${esc(ex)}</code>`).join(" ")}`;
    previewSrc.textContent = snippet();
  };

  const fieldHtml = (
    field: { name: string; type: string; required?: boolean; choices?: string[]; default?: unknown },
    positional: boolean
  ) => {
    if (field.choices?.length) {
      return `<label>${esc(field.name)} <select data-arg="${esc(field.name)}" data-pos="${positional ? "1" : "0"}">${field.choices
        .map((c) => `<option ${String(field.default) === c ? "selected" : ""}>${esc(c)}</option>`)
        .join("")}</select></label>`;
    }
    return `<label>${esc(field.name)} <input data-arg="${esc(field.name)}" data-pos="${positional ? "1" : "0"}" value="${esc(String(field.default ?? ""))}" /></label>`;
  };

  list.addEventListener("click", (event) => {
    const btn = (event.target as HTMLElement).closest("[data-code]");
    if (!btn) return;
    selectedCode = btn.getAttribute("data-code") || selectedCode;
    renderList();
  });
  search.addEventListener("input", renderList);
  search.addEventListener("keydown", (event) => {
    if (event.key === "Enter") event.preventDefault();
  });
  form.addEventListener("input", () => {
    previewSrc.textContent = snippet();
  });
  modal.addEventListener("keydown", (event) => {
    if (event.key === "Tab") {
      const focusable = Array.from(
        modal.querySelectorAll<HTMLElement>('button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), a[href]')
      ).filter((element) => element.offsetParent !== null);
      const first = focusable[0];
      const last = focusable[focusable.length - 1];
      if (first && last && event.shiftKey && document.activeElement === first) {
        event.preventDefault();
        last.focus();
      } else if (first && last && !event.shiftKey && document.activeElement === last) {
        event.preventDefault();
        first.focus();
      }
      return;
    }
    if (event.key !== "Enter") return;
    const target = event.target as HTMLElement;
    if (target.closest("[data-cancel], .dp-cmd, textarea")) return;
    event.preventDefault();
    insertSelected();
  });
  modal.querySelector("[data-insert]")?.addEventListener("click", insertSelected);
  modal.querySelector("[data-cancel]")?.addEventListener("click", closePalette);

  bindDocumentActions(renderedEl, {
    toggleSource: () => setMode(mode === "source" ? "rendered" : "source"),
    postId: boot.postId,
    formUrl: boot.rest.form,
    macroUrl: boot.rest.macro,
  });

  setMode(mode, false); // Initial render: don't write the stored preference back on every load.
  syncFallback();
  scheduleParse();
  renderStatus();
}

function esc(value: string): string {
  return value
    .replace(/&/g, "&amp;")
    .replace(/</g, "&lt;")
    .replace(/>/g, "&gt;")
    .replace(/"/g, "&quot;");
}
