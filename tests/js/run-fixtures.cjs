const fs = require("fs");
const path = require("path");
const { parse } = require("./parser.cjs");

const fixtures = JSON.parse(fs.readFileSync(path.join(__dirname, "../../grammar/fixtures.json"), "utf8"));
let failed = 0;

for (const fixture of fixtures) {
  const result = parse(fixture.source);
  // Diagnostics must match exactly: unexpected ones fail too.
  const codes = result.diagnostics.map((d) => d.code).sort();
  const want = fixture.diagnostics.map((d) => d.code).sort();
  if (JSON.stringify(codes) !== JSON.stringify(want)) {
    console.error(fixture.name, "diagnostics", codes, "expected", want);
    failed += 1;
  }
  for (const expected of fixture.diagnostics) {
    const got = result.diagnostics.find((d) => d.code === expected.code);
    if (got && expected.line !== undefined && (got.line !== expected.line || got.column !== expected.column)) {
      console.error(fixture.name, expected.code, "at", `${got.line}:${got.column}`, "expected", `${expected.line}:${expected.column}`);
      failed += 1;
    }
  }
  if (!matchTree(result.document.children, fixture.tree)) {
    console.error(fixture.name, "tree mismatch");
    failed += 1;
  }
}

// Limits the shared fixtures cannot express.
function check(name, ok) {
  if (!ok) {
    console.error(name);
    failed += 1;
  }
}
{
  // About 90 KB of nested indent trees used to overflow the call stack.
  let result;
  try {
    result = parse("$TR$$ID,2$".repeat(9000));
  } catch (error) {
    check(`deep nesting threw: ${error.message}`, false);
  }
  if (result) {
    const limitDiags = result.diagnostics.filter((d) => d.code === "E_COMMAND_LIMIT");
    check("deep nesting reports E_COMMAND_LIMIT once", limitDiags.length === 1);
  }
  check("command limit honours override", parse("$CR$$CR$$CR$", { maxCommands: 2 }).document.children.length === 2);
  check("byte limit counts UTF-8 bytes", parse("\u00e9\u00e9\u00e9", { maxBytes: 4 }).diagnostics.some((d) => d.code === "E_SOURCE_TOO_LARGE"));
  check("byte limit allows exact size", !parse("\u00e9\u00e9", { maxBytes: 4 }).diagnostics.length);
  check("token limit reports E_TOKEN_LIMIT", parse("a$CR$b$CR$c", { maxTokens: 2 }).diagnostics.some((d) => d.code === "E_TOKEN_LIMIT"));
}

if (failed) {
  console.error(failed, "fixture failures");
  process.exit(1);
}

console.log("parser fixtures ok", fixtures.length);

function matchTree(nodes, expected) {
  if (nodes.length !== expected.length) return false;
  return expected.every((want, i) => {
    const node = nodes[i];
    if (!node) return false;
    if (want.type && want.type !== node.type) return false;
    if (want.value !== undefined && want.value !== node.value) return false;
    if (want.line !== undefined && (want.line !== node.line || want.column !== node.column)) return false;
    if (want.arguments && !want.arguments.every((arg, j) => Object.entries(arg).every(([k, v]) => (node.arguments[j] || {})[k] === v))) return false;
    if (want.code && want.code !== node.code) return false;
    if (want.unknown && !node.unknown) return false;
    if (want.malformed && !node.malformed) return false;
    if (want.flags && JSON.stringify(want.flags) !== JSON.stringify(node.flags)) return false;
    if (want.children && !matchTree(node.children || [], want.children)) return false;
    return true;
  });
}
require("./song.test.cjs");
