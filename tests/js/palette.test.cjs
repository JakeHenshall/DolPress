// Unit tests for the command palette's search and command builder.
const path = require("path");
const assert = require("assert");
const Module = require("module");
const esbuild = require("esbuild");

const built = esbuild.buildSync({
  entryPoints: [path.join(__dirname, "../../src/editor/palette.ts")],
  bundle: true,
  format: "cjs",
  platform: "node",
  write: false,
});
const mod = new Module("palette");
mod._compile(built.outputFiles[0].text, "palette.cjs");
const { fieldsOf, matching, buildCommand } = mod.exports;
const { parse } = require("./parser.cjs");

const command = (code, label, help, schema = {}) => ({ code, label, help, group: "x", schema });
const colour = { name: "COLOR", type: "enum", choices: ["BLACK", "RED"], default: "BLACK" };
const FG = command("FG", "Foreground", "Text colour, also behind an image.", { positional: [colour], named: [colour] });
const IM = command("IM", "Image", "Attachment by ID.", { positional: [{ name: "TEXT", type: "string" }], named: [{ name: "ID", type: "int", required: true }] });
const TR = command("TR", "Tree", "Collapsible.", {
  flags: ["C", "-UL"],
  positional: [{ name: "TITLE", type: "string", default: "Section" }],
  named: [{ name: "TITLE", type: "string", default: "Section" }, { name: "OPEN", type: "bool", default: false }],
});
const CM = command("CM", "Move", "", { positional: [{ name: "LE", type: "int", default: 0 }, { name: "RE", type: "int", default: 0 }] });

// Search: a name match comes before a mention in another command's help.
assert.deepStrictEqual(matching([FG, IM, TR], "image").map((c) => c.code), ["IM", "FG"]);
assert.deepStrictEqual(matching([FG, IM, TR], "tr").map((c) => c.code)[0], "TR");
assert.deepStrictEqual(matching([FG, IM, TR], " ").map((c) => c.code), ["FG", "IM", "TR"]);
assert.deepStrictEqual(matching([FG, IM, TR], "zzz"), []);

// A field that can be given by position or by name is asked for once.
assert.deepStrictEqual(fieldsOf(FG).map((f) => [f.name, f.positional]), [["COLOR", true]]);
assert.deepStrictEqual(fieldsOf(TR).map((f) => f.name), ["TITLE", "OPEN"]);

// Building: flags keep their own sign, defaults are left out.
const values = (map) => (field) => map[field.name] ?? "";
assert.strictEqual(buildCommand(TR, ["C", "-UL"], values({ TITLE: "More", OPEN: "false" })), '$TR+C-UL,"More"$');
assert.strictEqual(buildCommand(TR, [], values({ TITLE: "Section", OPEN: "true" })), '$TR,OPEN="true"$');
assert.strictEqual(buildCommand(FG, [], values({ COLOR: "RED" })), '$FG,"RED"$');
assert.strictEqual(buildCommand(IM, [], values({ ID: "12" })), "$IM,ID=12$");
// A positional value keeps its place when an earlier one is a default.
assert.strictEqual(buildCommand(CM, [], values({ LE: "0", RE: "3" })), "$CM,0,3$");
assert.strictEqual(buildCommand(CM, [], values({ LE: "4", RE: "0" })), "$CM,4$");

// Whatever is typed comes back from the parser unchanged.
for (const text of ['Say "hi"', "C:\\temp\\", 'a\\"b', "007", "$5 off", "x,y=z"]) {
  const source = buildCommand(IM, [], values({ TEXT: text, ID: "1" }));
  const result = parse(source);
  assert.deepStrictEqual(result.diagnostics, [], source);
  const first = result.document.children[0].arguments[0];
  assert.strictEqual(String(first.value), text, source);
}

console.log("Palette tests passed.");
