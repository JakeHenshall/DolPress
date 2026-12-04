import { bindDocumentActions } from "../runtime/actions";

const root = document.querySelector(".dolpress-document");
if (root instanceof HTMLElement) {
  const front = (window as unknown as { dolpressFront?: { rest: string } }).dolpressFront;
  // The renderer stamps the post id on the document wrapper (and on forms).
  const postId = Number(
    root.getAttribute("data-dolpress-post") ||
      root.querySelector<HTMLElement>("[data-dolpress-post]")?.getAttribute("data-dolpress-post") ||
      "0"
  );
  bindDocumentActions(root, {
    postId,
    formUrl: front ? `${front.rest}form` : undefined,
    macroUrl: front ? `${front.rest}macro` : undefined,
  });
}
