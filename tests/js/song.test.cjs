// Unit tests for the TempleOS Play() note parser (src/runtime/song.ts).
// The package build does not emit this module, so bundle it in memory.
const path = require("path");
const assert = require("assert");
const Module = require("module");
const esbuild = require("esbuild");

const built = esbuild.buildSync({
  entryPoints: [path.join(__dirname, "../../src/runtime/song.ts")],
  bundle: true,
  format: "cjs",
  platform: "node",
  write: false,
});
const mod = new Module("song");
mod._compile(built.outputFiles[0].text, "song.cjs");
const { parseSong, onaToFreq } = mod.exports;

const close = (a, b) => Math.abs(a - b) < 0.01;
const freqs = (song) => parseSong(song).map((n) => (n.freq === null ? null : Math.round(n.freq * 100) / 100));
const secs = (song) => parseSong(song).map((n) => Math.round(n.seconds * 1000) / 1000);

// Pitch: A4 is ona 60 = 440 Hz, middle C (C4) is ona 51.
assert.ok(close(onaToFreq(60), 440));
assert.deepStrictEqual(freqs("A"), [440]);
assert.deepStrictEqual(freqs("C"), [261.63]);
// A and B belong to the octave above C: 4C ... 4A 4B rise in pitch.
assert.deepStrictEqual(freqs("4CDEFGAB"), [261.63, 293.66, 329.63, 349.23, 392, 440, 493.88]);
// Octave digits persist until changed.
assert.deepStrictEqual(freqs("5CC3C"), [523.25, 523.25, 130.81]);
// Sharps and flats, including the octave wrap at B/C.
assert.deepStrictEqual(freqs("4C#Db"), [277.18, 277.18]);
assert.deepStrictEqual(freqs("4Cb"), [246.94]);
assert.deepStrictEqual(freqs("4B#"), [523.25]);
assert.deepStrictEqual(freqs("4Ab"), [415.3]);
// Lowercase e and b are a duration and a flat, never notes E and B.
assert.deepStrictEqual(freqs("eE"), [329.63]);
assert.deepStrictEqual(freqs("Eb"), [311.13]);

// Durations at tempo 2.5 quarter notes a second; they persist.
assert.deepStrictEqual(secs("wChCqCeCsCC"), [1.6, 0.8, 0.4, 0.2, 0.1, 0.1]);
// t is 2/3 and . is 1.5x of the current duration, cumulatively.
assert.deepStrictEqual(secs("qtCC"), [0.267, 0.267]);
assert.deepStrictEqual(secs("q.C"), [0.6]);
assert.deepStrictEqual(secs("q.tC"), [0.4]);

// Rests: any other note character keeps time with no pitch.
assert.deepStrictEqual(freqs("CRD"), [261.63, null, 293.66]);
// Spaces are skipped, meters are parsed and ignored, ( ties the next note.
assert.deepStrictEqual(freqs("C M3/4 D"), [261.63, 293.66]);
const tied = parseSong("(CD");
assert.strictEqual(tied[0].tie, true);
assert.strictEqual(tied[1].tie, false);
assert.deepStrictEqual(parseSong(""), []);
assert.deepStrictEqual(parseSong("4q"), []);

// Stacked dots or triplets never make a note endless (or not a number).
assert.ok(parseSong("q" + ".".repeat(5000) + "C")[0].seconds <= 16 / 2.5);
assert.ok(parseSong("q" + "t".repeat(5000) + ".".repeat(5000) + "C")[0].seconds > 0);

console.log("song parser ok");
