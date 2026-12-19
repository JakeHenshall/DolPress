import { parse, setKnownCodes, type Limits, type ParseResult } from "../parser/index";

type Request = { id: number; source: string; known?: string[]; limits?: Partial<Limits> };

self.onmessage = (event: MessageEvent<Request>) => {
  const { id, source, known, limits } = event.data;
  let result: ParseResult;
  try {
    if (known?.length) setKnownCodes(known);
    result = parse(source, limits);
  } catch (error) {
    // Never leave the editor showing stale diagnostics: report the failure.
    result = {
      grammar: "0.2",
      document: { type: "document", children: [] },
      diagnostics: [
        {
          severity: "error",
          code: "E_PARSER_FAILED",
          message: `The live checker could not parse this document (${error instanceof Error ? error.message : "unknown error"}). The server preview is still authoritative.`,
          line: 1,
          column: 1,
          offset: 0,
          length: 0,
        },
      ],
    };
  }
  (self as unknown as Worker).postMessage({ id, result });
};
