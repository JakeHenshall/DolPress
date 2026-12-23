/**
 * TempleOS Play() note grammar (Adam/ASnd.HC), mirrored for the web.
 *
 * Before each note, any run of these set persistent state:
 *   `(`          tie: the next note sounds through its release gap
 *   `M3/4`       meter (parsed and ignored: it does not change timing)
 *   `0`-`9`      octave (middle C is octave 4)
 *   `w h q e s`  whole, half, quarter, eighth, sixteenth duration
 *   `t`          2/3 of the current duration (triplet)
 *   `.`          1.5 times the current duration (dotted)
 * Then one note: `A`-`G` with an optional `b` (flat) or `#` (sharp). Any other
 * character is a rest of the current duration, as natively (where any
 * character past `G` maps to ona 0). Whitespace is skipped.
 *
 * Tempo is 2.5 quarter notes per second and notes sound for 90% of their
 * length (music.tempo and music.stacatto_factor defaults).
 */
export type SongNote = { freq: number | null; seconds: number; tie: boolean };

export const SONG_TEMPO = 2.5;
export const SONG_STACCATO = 0.9;
const MAX_NOTES = 2000;
// Repeated dots and triplets multiply; keep a note between 1/64 and 16 beats.
const beats = (length: number) => Math.min(16, Math.max(1 / 64, length));
const NOTE_MAP = [0, 2, 3, 5, 7, 8, 10]; // A..G as music.note_map.
const LENGTHS: Record<string, number> = { w: 4, h: 2, q: 1, e: 0.5, s: 0.25 };

/** Ona (piano key number) to Hz. Ona 60 is A 440. */
export function onaToFreq(ona: number): number {
  return (440 / 32) * 2 ** (ona / 12);
}

export function parseSong(song: string): SongNote[] {
  const out: SongNote[] = [];
  let octave = 4;
  let len = 1;
  let i = 0;
  const n = song.length;
  while (i < n && out.length < MAX_NOTES) {
    let tie = false;
    for (;;) {
      const ch = song[i];
      if (ch === undefined) break;
      if (/\s/.test(ch)) i++;
      else if (ch === "(") (tie = true), i++;
      else if (ch === "M") {
        i++;
        if (/\d/.test(song[i] ?? "")) i++;
        if (song[i] === "/") i++;
        if (/\d/.test(song[i] ?? "")) i++;
      } else if (ch >= "0" && ch <= "9") (octave = Number(ch)), i++;
      else if (LENGTHS[ch]) (len = LENGTHS[ch] ?? 1), i++;
      else if (ch === "t") (len = beats((2 * len) / 3)), i++;
      else if (ch === ".") (len = beats(len * 1.5)), i++;
      else break;
    }
    const ch = song[i++];
    if (ch === undefined) break;
    let freq: number | null = null;
    const idx = ch.charCodeAt(0) - 65;
    if (idx >= 0 && idx < 7) {
      let note = NOTE_MAP[idx] ?? 0;
      let oct = octave;
      if (song[i] === "b") {
        if (--note === 2) oct--;
        i++;
      } else if (song[i] === "#") {
        if (++note === 3) oct++;
        i++;
      }
      // Note2Ona: A, A#, B belong to the octave above C.
      freq = onaToFreq(note < 3 ? (oct + 1) * 12 + note : oct * 12 + note);
    }
    out.push({ freq, seconds: len / SONG_TEMPO, tie });
  }
  return out;
}
