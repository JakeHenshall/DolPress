// Command palette logic without the DOM: search ranking and building the
// `$CODE,...$` text a form describes.

export type Field = {
  name: string;
  type: string;
  required?: boolean;
  choices?: string[];
  default?: unknown;
  min?: number;
  max?: number;
};

export type Command = {
  code: string;
  label: string;
  help: string;
  group: string;
  examples?: string[];
  schema: { flags?: string[]; positional?: Field[]; named?: Field[] };
};

export type FormField = Field & { positional: boolean };

/** Fields to ask for. One that has a position and a name is listed once. */
export function fieldsOf(command: Command): FormField[] {
  const positional = command.schema.positional || [];
  const taken = new Set(positional.map((field) => field.name));
  return [
    ...positional.map((field) => ({ ...field, positional: true })),
    ...(command.schema.named || []).filter((field) => !taken.has(field.name)).map((field) => ({ ...field, positional: false })),
  ];
}

/** Commands matching a search, best first: code, then name, then help text. */
export function matching(commands: Command[], query: string): Command[] {
  const q = query.trim().toLowerCase();
  if (!q) return commands;
  const rank = ({ code, label, help }: Command) => {
    const name = label.toLowerCase();
    if (code.toLowerCase() === q) return 0;
    if (name.startsWith(q)) return 1;
    if (name.includes(q)) return 2;
    return help.toLowerCase().includes(q) ? 3 : 4;
  };
  return commands
    .map((command) => ({ command, order: rank(command) }))
    .filter(({ order }) => order < 4)
    .sort((a, b) => a.order - b.order)
    .map(({ command }) => command);
}

function write(field: Field, text: string): string {
  if (field.type === "int" && /^-?\d+$/.test(text)) return text;
  return '"' + text.replace(/[\\"]/g, "\\$&") + '"';
}

/** Values equal to a default are left out unless a later position needs them. */
export function buildCommand(command: Command, flags: string[], value: (field: FormField) => string): string {
  const positions: string[] = [];
  const named: string[] = [];
  let used = 0;
  for (const field of fieldsOf(command)) {
    const preset = String(field.default ?? "");
    const text = value(field) || preset;
    if (field.positional) {
      positions.push(write(field, text));
      if (text !== preset) used = positions.length;
    } else if (text !== preset) {
      named.push(field.name + "=" + write(field, text));
    }
  }
  // Native minus flags already carry their sign.
  const signed = flags.map((flag) => (/^[+-]/.test(flag) ? flag : "+" + flag)).join("");
  return "$" + [command.code + signed, ...positions.slice(0, used), ...named].join(",") + "$";
}
