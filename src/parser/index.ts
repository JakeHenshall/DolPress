export type Diagnostic = {
  severity: string;
  code: string;
  message: string;
  line: number;
  column: number;
  offset: number;
  length: number;
  help?: string | null;
};

export type Argument = { name: string; value: string | number | boolean; kind: string };

export type Node =
  | { type: "text"; value: string; offset: number; length: number; line: number; column: number }
  | {
      type: "command";
      code: string;
      flags: string[];
      arguments: Argument[];
      children: Node[];
      unknown: boolean;
      malformed: boolean;
      raw: string;
      offset: number;
      length: number;
      line: number;
      column: number;
    };

export type ParseResult = {
  grammar: string;
  document: { type: "document"; children: Node[] };
  diagnostics: Diagnostic[];
};

const CORE_KNOWN = [
  "TX", "CR", "FG", "BG", "UL", "IV", "HL", "LK", "BT", "TR", "IM", "HR",
  "WS", "WG", "WT", "WA", "WN", "WL", "WP", "WC", "WX", "WM", "WB",
  "SR", "TB", "PB", "PL", "LM", "RM", "HD", "FO", "ID", "FD", "BD", "WW", "BK",
  "SX", "SY", "CM", "AN", "MK", "CU", "PT", "CL",
  "DA", "CB", "LS", "MU", "HX", "MA", "SP", "SO", "HC", "IB", "IS", "ER",
];
let KNOWN = new Set(CORE_KNOWN);
const PAIRED = new Set(["TR"]);

// Read by tests/js/run-fixtures.cjs to check it matches Codes::CORE in PHP.
export const CORE_CODES: readonly string[] = CORE_KNOWN;

export function setKnownCodes(codes: string[]): void {
  KNOWN = new Set(codes.length ? codes.map((c) => c.toUpperCase()) : CORE_KNOWN);
}

export type Limits = { maxBytes: number; maxTokens: number; maxCommands: number; maxNest: number };

export const DEFAULT_LIMITS: Limits = { maxBytes: 102400, maxTokens: 20000, maxCommands: 200, maxNest: 8 };

const encoder = new TextEncoder();

export function parse(source: string, overrides: Partial<Limits> = {}, known?: string[]): ParseResult {
  if (known?.length) setKnownCodes(known);
  const limits: Limits = { ...DEFAULT_LIMITS, ...overrides };
  const diagnostics: Diagnostic[] = [];
  let input = source;
  // The limit is in bytes, matching the PHP parser, not UTF-16 units.
  const bytes = encoder.encode(input);
  if (bytes.length > limits.maxBytes) {
    diagnostics.push(diag("error", "E_SOURCE_TOO_LARGE", `Source exceeds the maximum of ${limits.maxBytes} bytes.`, 1, 1, 0, input.length, "Reduce the document size or raise the limit in DolPress settings."));
    input = new TextDecoder().decode(bytes.slice(0, limits.maxBytes)).replace(/\uFFFD$/, "");
  }

  const children: Node[] = [];
  const stack: { code: string; node: Extract<Node, { type: "command" }>; children: Node[] }[] = [];
  let i = 0;
  let line = 1;
  let column = 1;
  let tokens = 0;
  let commands = 0;

  const advance = (n = 1) => {
    for (let k = 0; k < n; k += 1) {
      if (i >= input.length) return;
      // LF, CRLF and a lone CR each end one line.
      if (input[i] === "\n" || (input[i] === "\r" && input[i + 1] !== "\n")) {
        line += 1;
        column = 1;
      } else {
        column += 1;
      }
      i += 1;
    }
  };

  const append = (node: Node) => {
    if (stack.length === 0) children.push(node);
    else stack[stack.length - 1].children.push(node);
  };

  const consumeUntilDollar = () => {
    while (i < input.length && input[i] !== "$") advance();
    if (input[i] === "$") advance();
  };

  const malformedNode = (cmdStart: number, cmdLine: number, cmdCol: number): Node => ({
    type: "command",
    code: "??",
    flags: [],
    arguments: [],
    children: [],
    unknown: true,
    malformed: true,
    raw: input.slice(cmdStart, i),
    offset: cmdStart,
    length: i - cmdStart,
    line: cmdLine,
    column: cmdCol,
  });

  let commandLimitReported = false;

  while (i < input.length) {
    if (tokens >= limits.maxTokens) {
      diagnostics.push(diag("error", "E_TOKEN_LIMIT", `Token limit of ${limits.maxTokens} reached; remaining source was skipped.`, line, column, i, input.length - i));
      break;
    }
    if (input[i] !== "$") {
      let value = "";
      const off = i;
      const l = line;
      const c = column;
      while (i < input.length && input[i] !== "$") {
        value += input[i];
        advance();
      }
      if (value) append({ type: "text", value, offset: off, length: value.length, line: l, column: c });
      tokens += 1;
      continue;
    }

    if (input[i + 1] === "$") {
      append({ type: "text", value: "$", offset: i, length: 2, line, column });
      advance(2);
      tokens += 1;
      continue;
    }

    const cmdStart = i;
    const cmdLine = line;
    const cmdCol = column;
    advance();

    if (input[i] === "/") {
      advance();
      const code = readCode().toUpperCase();
      if (code.length !== 2) {
        diagnostics.push(diag("error", "E_CLOSE_CODE", "Closing command is missing a two-character code.", cmdLine, cmdCol, cmdStart, 1));
        consumeUntilDollar();
        append(malformedNode(cmdStart, cmdLine, cmdCol));
        tokens += 1;
        continue;
      }
      skipSpaces();
      if (input[i] === "$") advance();
      else diagnostics.push(diag("error", "E_UNTERMINATED", "Command is missing a closing dollar.", cmdLine, cmdCol, cmdStart, 1));
      const top = stack[stack.length - 1];
      if (!top || top.code !== code) {
        diagnostics.push(diag("error", "E_UNMATCHED_CLOSE", `Closing $/${code}$ does not match an open command.`, cmdLine, cmdCol, cmdStart, i - cmdStart));
      } else {
        stack.pop();
        const length = i - top.node.offset;
        append({ ...top.node, children: top.children, length, raw: input.slice(top.node.offset, i) });
      }
      tokens += 1;
      continue;
    }

    const code = readCode().toUpperCase();
    if (code.length !== 2) {
      diagnostics.push(diag("error", "E_BAD_CODE", "A command starts with two letters. To show a dollar sign, type $$.", cmdLine, cmdCol, cmdStart, 1, "Use a command such as $CR$ or $TX,\"text\"$."));
      consumeUntilDollar();
      append(malformedNode(cmdStart, cmdLine, cmdCol));
      tokens += 1;
      continue;
    }

    const { flags, args } = readHeader();

    if (input[i] === "$") advance();
    else {
      diagnostics.push(diag("error", "E_UNTERMINATED", "Command is missing a closing dollar.", cmdLine, cmdCol, cmdStart, 1));
      consumeUntilDollar();
    }

    commands += 1;
    if (commands > limits.maxCommands) {
      if (!commandLimitReported) {
        diagnostics.push(diag("error", "E_COMMAND_LIMIT", `Command limit of ${limits.maxCommands} reached.`, cmdLine, cmdCol, cmdStart, i - cmdStart));
        commandLimitReported = true;
      }
      tokens += 1;
      continue;
    }
    const unknown = !KNOWN.has(code);
    if (unknown) diagnostics.push(diag("warning", "W_UNKNOWN_COMMAND", `Unknown command $${code}$.`, cmdLine, cmdCol, cmdStart, i - cmdStart));

    const node: Extract<Node, { type: "command" }> = {
      type: "command",
      code,
      flags,
      arguments: args,
      children: [],
      unknown,
      malformed: false,
      raw: input.slice(cmdStart, i),
      offset: cmdStart,
      length: i - cmdStart,
      line: cmdLine,
      column: cmdCol,
    };

    // Only $TR$ pairs with $/TR$, and only when it is not a native tree
    // (a widget followed by $ID,+n$). Depth is limited by normalizeTrees().
    if (PAIRED.has(code) && !(code === "TR" && looksLikeIndentTree())) stack.push({ code, node, children: [] });
    else append(node);
    tokens += 1;
  }

  // An unclosed $TR$ is a valid widget: it keeps no body here and its
  // contents follow it, where normalizeTrees() may attach an $ID$ scope.
  while (stack.length) {
    const open = stack.pop()!;
    append(open.node);
    for (const child of open.children) append(child);
  }

  const normalised = normalizeTrees(children, diagnostics, limits.maxNest);

  // Flags then, after the first comma, arguments, up to (not including) the
  // closing "$". Mirrors Lexer::read_command_body().
  function readHeader(): { flags: string[]; args: Argument[] } {
    const flags: string[] = [];
    // "+NAME" sets a flag and "-NAME" clears one (native DolDoc, e.g.
    // $MU-UL,...$). A cleared flag is kept with its leading "-".
    while (input[i] === "+" || input[i] === "-") {
      const sign = input[i];
      advance();
      const flag = readIdent();
      if (!flag) {
        diagnostics.push(diag("error", "E_BAD_FLAG", "Flag names must be alphanumeric.", line, column, i, 1));
        break;
      }
      flags.push((sign === "-" ? "-" : "") + flag.toUpperCase());
    }
    skipSpaces();
    const args: Argument[] = [];
    if (input[i] === ",") {
      advance();
      skipSpaces();
      while (i < input.length && input[i] !== "$") {
        skipSpaces();
        if (input[i] === ",") {
          advance();
          continue;
        }
        if (input[i] === "$") break;
        const arg = readArgument();
        if (arg) args.push(arg);
        else {
          diagnostics.push(diag("error", "E_BAD_ARGUMENT", "Could not parse command argument.", line, column, i, 1));
          while (i < input.length && input[i] !== "," && input[i] !== "$") advance();
        }
      }
    }
    return { flags, args };
  }

  // Native DolDoc trees are a $TR$ widget followed (after optional
  // whitespace) by $ID,+n$. Reads the next command speculatively and
  // restores the position, like Parser::is_indent_scoped_tree().
  function looksLikeIndentTree(): boolean {
    const saved = { i, line, column, diagnostics: diagnostics.length };
    let result = false;
    while (i < input.length && " \t\n\r\0\x0B".includes(input[i])) advance();
    if (input[i] === "$") {
      advance();
      if (readCode().toUpperCase() === "ID") result = indentDelta(readHeader().args) > 0;
    }
    i = saved.i;
    line = saved.line;
    column = saved.column;
    diagnostics.length = saved.diagnostics;
    return result;
  }

  function readCode(): string {
    let out = "";
    for (let n = 0; n < 2 && /[A-Za-z]/.test(input[i] || ""); n += 1) {
      out += input[i];
      advance();
    }
    return out;
  }

  function readIdent(): string {
    let out = "";
    while (/[A-Za-z0-9_]/.test(input[i] || "")) {
      out += input[i];
      advance();
    }
    return out;
  }

  function skipSpaces() {
    while (input[i] === " " || input[i] === "\t") advance();
  }

  function readString(): string {
    advance();
    let out = "";
    // Where the first unescaped "$" was, so a missing closing quote recovers
    // there instead of swallowing the rest of the document.
    let firstDollar: { i: number; line: number; column: number; length: number } | null = null;
    while (i < input.length) {
      if (input[i] === '"') {
        advance();
        return out;
      }
      if (input[i] === "$" && !firstDollar) firstDollar = { i, line, column, length: out.length };
      if (input[i] === "\\") {
        const next = input[i + 1] || "";
        advance(2);
        out += next === "n" ? "\n" : next === "t" ? "\t" : next;
        continue;
      }
      out += input[i];
      advance();
    }
    if (firstDollar) {
      i = firstDollar.i;
      line = firstDollar.line;
      column = firstDollar.column;
      out = out.slice(0, firstDollar.length);
    }
    diagnostics.push(diag("error", "E_UNTERMINATED_STRING", "String is missing a closing quote.", line, column, i, 1));
    return out;
  }

  function readNumber(): number {
    const startOff = i;
    if (input[i] === "-" || input[i] === "+") advance();
    while (/\d/.test(input[i] || "")) advance();
    if (input[i] === "." && /\d/.test(input[i + 1] || "")) {
      advance();
      while (/\d/.test(input[i] || "")) advance();
      return parseFloat(input.slice(startOff, i));
    }
    return parseInt(input.slice(startOff, i), 10);
  }

  function readValue(): Argument {
    if (input[i] === '"') return { name: "", value: readString(), kind: "string" };
    if (/\d/.test(input[i] || "") || ((input[i] === "-" || input[i] === "+") && /\d/.test(input[i + 1] || ""))) {
      return { name: "", value: readNumber(), kind: "number" };
    }
    const ident = readIdent();
    const upper = ident.toUpperCase();
    if (upper === "TRUE" || upper === "FALSE") return { name: "", value: upper === "TRUE", kind: "boolean" };
    return { name: "", value: ident, kind: "ident" };
  }

  function readArgument(): Argument | null {
    skipSpaces();
    if (!input[i] || input[i] === "$") return null;
    if (input[i] === '"') return { name: "", value: readString(), kind: "string" };
    if (/\d/.test(input[i]) || ((input[i] === "-" || input[i] === "+") && /\d/.test(input[i + 1] || ""))) {
      return { name: "", value: readNumber(), kind: "number" };
    }
    const ident = readIdent();
    if (!ident) return null;
    skipSpaces();
    if (input[i] === "=") {
      advance();
      skipSpaces();
      const value = readValue();
      return { name: ident.toUpperCase(), value: value.value, kind: value.kind };
    }
    const upper = ident.toUpperCase();
    if (upper === "TRUE" || upper === "FALSE") return { name: "", value: upper === "TRUE", kind: "boolean" };
    return { name: "", value: ident, kind: "ident" };
  }

  return {
    grammar: "0.2",
    document: { type: "document", children: normalised },
    diagnostics,
  };
}

// Mirrors TreeNormalizer::delta_from_arguments(): DELTA=, N= or the first
// positional argument, whichever numeric one comes first.
function indentDelta(args: Argument[]): number {
  let positional = 0;
  for (const arg of args) {
    const key = arg.name !== "" ? arg.name : `_${positional++}`;
    if (key !== "DELTA" && key !== "N" && key !== "_0") continue;
    if (typeof arg.value === "number") return Math.trunc(arg.value);
    if (typeof arg.value === "string" && /^[+-]?\d+(\.\d+)?$/.test(arg.value)) return Math.trunc(parseFloat(arg.value));
  }
  return 0;
}

type Command = Extract<Node, { type: "command" }>;

function withChildren(node: Command, children: Node[]): Command {
  return { ...node, children };
}

// Whitespace as PHP's trim() sees it, so both parsers agree.
function isBlank(value: string): boolean {
  return /^[ \t\n\r\0\x0B]*$/.test(value);
}

// A $TR$ that did not pair with $/TR$: it may own a native $ID$ scope.
function openTree(node: Node): Command | null {
  return node.type === "command" && node.code === "TR" && node.children.length === 0 ? node : null;
}

// Mirrors TreeNormalizer::normalize(): attach native tree bodies, then bound
// the depth so no tree nests deeper than maxNest.
function normalizeTrees(nodes: Node[], diagnostics: Diagnostic[], maxNest: number): Node[] {
  return limitDepth(attachTrees(nodes), diagnostics, maxNest, 0);
}

function attachTrees(nodes: Node[]): Node[] {
  const out: Node[] = [];
  let i = 0;
  while (i < nodes.length) {
    const node = nodes[i];
    const tree = openTree(node);
    if (tree) {
      const scope = indentScope(nodes, i + 1);
      out.push(scope.consumed ? withChildren(tree, scope.body) : tree);
      i += 1 + scope.consumed;
      continue;
    }
    out.push(node.type === "command" && node.children.length ? withChildren(node, attachTrees(node.children)) : node);
    i += 1;
  }
  return out;
}

// The $ID,+n$ ... $ID,-n$ scope that follows an open tree (whitespace may come
// first). Nested open trees take their own scope, so their $ID$s are not
// counted here. Returns nothing when the next command is not $ID,+n$.
function indentScope(nodes: Node[], start: number): { body: Node[]; consumed: number } {
  let i = start;
  while (i < nodes.length) {
    const node = nodes[i];
    if (node.type !== "text" || !isBlank(node.value)) break;
    i += 1;
  }
  const first = nodes[i];
  if (!first || first.type !== "command" || first.code !== "ID" || indentDelta(first.arguments) <= 0) return { body: [], consumed: 0 };

  const body: Node[] = nodes.slice(start, i);
  let indent = 0;
  while (i < nodes.length) {
    const node = nodes[i];
    const tree = openTree(node);
    if (tree) {
      const inner = indentScope(nodes, i + 1);
      body.push(inner.consumed ? withChildren(tree, inner.body) : tree);
      i += 1 + inner.consumed;
      continue;
    }
    i += 1;
    if (node.type === "command" && node.code === "ID") {
      body.push(node);
      indent += indentDelta(node.arguments);
      if (indent <= 0) break;
      continue;
    }
    body.push(node.type === "command" && node.children.length ? withChildren(node, attachTrees(node.children)) : node);
  }
  return { body, consumed: i - start };
}

// A tree at depth >= maxNest reports E_NESTING_LIMIT once and keeps its body
// flat: its children follow it as siblings instead of nesting deeper.
function limitDepth(nodes: Node[], diagnostics: Diagnostic[], maxNest: number, depth: number): Node[] {
  const out: Node[] = [];
  for (const node of nodes) {
    if (node.type !== "command" || node.children.length === 0) {
      out.push(node);
      continue;
    }
    if (depth < maxNest) {
      out.push(withChildren(node, limitDepth(node.children, diagnostics, maxNest, depth + 1)));
      continue;
    }
    diagnostics.push(diag("error", "E_NESTING_LIMIT", `Nesting exceeds the maximum depth of ${maxNest}.`, node.line, node.column, node.offset, node.length));
    out.push(withChildren(node, []));
    out.push(...limitDepth(node.children, diagnostics, maxNest, depth));
  }
  return out;
}

function diag(severity: string, code: string, message: string, line: number, column: number, offset: number, length: number, help?: string): Diagnostic {
  return { severity, code, message, line, column, offset, length, help };
}

export function highlight(source: string | ParseResult): { offset: number; length: number; cls: string }[] {
  const parsed = typeof source === "string" ? parse(source) : source;
  const spans: { offset: number; length: number; cls: string }[] = [];
  const walk = (nodes: Node[]) => {
    for (const node of nodes) {
      if (node.type === "text") spans.push({ offset: node.offset, length: node.length, cls: "dp-text" });
      else {
        spans.push({ offset: node.offset, length: node.length, cls: node.malformed ? "dp-error" : "dp-cmd" });
        walk(node.children);
      }
    }
  };
  walk(parsed.document.children);
  return spans;
}
