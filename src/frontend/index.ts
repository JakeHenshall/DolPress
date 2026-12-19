import { bindDocumentActions } from "../runtime/actions";

// Archives, the blog index and search show several documents on one page;
// bind each with its own post id (stamped on the wrapper by the renderer).
const front = (window as unknown as { dolpressFront?: { rest: string } }).dolpressFront;
document.querySelectorAll<HTMLElement>(".dolpress-document").forEach((root) => {
  const postId = Number(
    root.getAttribute("data-dolpress-post") ||
      root.querySelector<HTMLElement>("[data-dolpress-post]")?.getAttribute("data-dolpress-post") ||
      "0"
  );
  // Messages come from dolpressFront.strings inside bindDocumentActions.
  // toggle-source and preview render as plain text outside the editor, so
  // there is no toggleSource handler here.
  bindDocumentActions(root, {
    postId,
    formUrl: front ? `${front.rest}form` : undefined,
    macroUrl: front ? `${front.rest}macro` : undefined,
  });
});
