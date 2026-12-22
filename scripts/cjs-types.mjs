// Copies each dist/**/*.d.ts to a .d.cts twin with relative imports pointing at .cjs, so
// `require()` users get CommonJS types (the packages are "type": "module").
// Usage: node ../../scripts/cjs-types.mjs dist
import { readdirSync, readFileSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';

const root = process.argv[2] ?? 'dist';
for (const entry of readdirSync(root, { recursive: true })) {
  const file = join(root, String(entry));
  if (!file.endsWith('.d.ts')) continue;
  const source = readFileSync(file, 'utf8')
    .replace(/((?:from|import)\s*\(?\s*['"])(\.{1,2}\/[^'"]+?)\.js(['"])/g, '$1$2.cjs$3');
  writeFileSync(file.slice(0, -'.d.ts'.length) + '.d.cts', source);
}
