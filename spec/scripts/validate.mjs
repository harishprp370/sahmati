// Checks the spec itself:
// - every JSON schema compiles in strict mode;
// - conformance/base.json, and every case's config merged over it, is a valid config
//   (unless the case is about rejecting that config);
// - every case matches conformance/case.schema.json, its id matches its file name,
//   it cites rule ids that exist in behaviour.md, uses documented error codes,
//   and only refers ($name.field) to results saved by an earlier step.
import { readFileSync, readdirSync } from 'node:fs';
import { join, dirname, basename } from 'node:path';
import { fileURLToPath } from 'node:url';
import Ajv2020 from 'ajv/dist/2020.js';
import addFormats from 'ajv-formats';

const root = join(dirname(fileURLToPath(import.meta.url)), '..');
const read = (p) => readFileSync(join(root, p), 'utf8');
const json = (p) => JSON.parse(read(p));
const errors = [];
const fail = (where, msg) => errors.push(`${where}: ${msg}`);

const ajv = new Ajv2020({ strict: true, strictRequired: false, allErrors: true, allowUnionTypes: true });
addFormats(ajv);

const schemas = {};
for (const f of readdirSync(join(root, 'schemas')).filter((f) => f.endsWith('.json'))) {
  try {
    const s = json(`schemas/${f}`);
    ajv.addSchema(s, f);
    schemas[f] = s;
  } catch (e) { fail(`schemas/${f}`, e.message); }
}
for (const f of Object.keys(schemas)) {
  try { if (!ajv.getSchema(f)) fail(`schemas/${f}`, 'did not compile'); } catch (e) { fail(`schemas/${f}`, e.message); }
}
const caseSchema = ajv.compile(json('conformance/case.schema.json'));
let configValid = () => true;
try { configValid = ajv.getSchema('config.schema.json') ?? configValid; } catch { /* reported above */ }
const show = (errs) => (errs ?? []).map((e) => `${e.instancePath || '/'} ${e.message}`).join('; ');

const merge = (a, b) => {
  if (b === null || typeof b !== 'object' || Array.isArray(b)) return b;
  const out = { ...(a && typeof a === 'object' && !Array.isArray(a) ? a : {}) };
  for (const [k, v] of Object.entries(b)) out[k] = merge(out[k], v);
  return out;
};

const base = json('conformance/base.json');
if (!configValid(base)) fail('conformance/base.json', show(configValid.errors));

const behaviour = read('behaviour.md');
const ruleIds = new Set([...behaviour.matchAll(/\b([A-Z]{1,3}-\d+)\b/g)].map((m) => m[1]));
const lawRef = /^(s\.|Rule |First Schedule|Third Schedule|Fourth Schedule)/;
const codeBlock = read('conformance/README.md').match(/## Error codes\s+([\s\S]*?)(\n\n|$)/);
const codes = new Set((codeBlock?.[1].match(/`([A-Z_]+)`/g) ?? []).map((c) => c.slice(1, -1)));
if (!codes.size) fail('conformance/README.md', 'no "## Error codes" list found');

const ids = new Set();
const files = readdirSync(join(root, 'conformance/cases')).filter((f) => f.endsWith('.json')).sort();
for (const f of files) {
  const where = `conformance/cases/${f}`;
  let c;
  try { c = json(`conformance/cases/${f}`); } catch (e) { fail(where, e.message); continue; }
  if (!caseSchema(c)) { fail(where, show(caseSchema.errors)); continue; }
  if (c.id !== basename(f, '.json')) fail(where, `id "${c.id}" does not match the file name`);
  if (ids.has(c.id)) fail(where, `duplicate id ${c.id}`);
  ids.add(c.id);
  for (const r of c.rules) if (!lawRef.test(r) && !ruleIds.has(r)) fail(where, `cites rule ${r}, which behaviour.md does not define`);

  const rejectsConfig = c.steps.some((s) => s.op === 'config.validate' && s.expect?.ok === false);
  const merged = merge(base, c.config ?? {});
  if (!rejectsConfig && !configValid(merged)) fail(where, `config is not valid: ${show(configValid.errors)}`);

  const saved = new Set();
  c.steps.forEach((s, i) => {
    const text = JSON.stringify(s.args ?? {}) + JSON.stringify(s.expect ?? {});
    for (const m of text.matchAll(/"\$([a-z][a-z0-9_]*)(\.[a-z0-9_.]+)?"/g)) {
      if (!saved.has(m[1])) fail(where, `step ${i + 1} (${s.op}) uses $${m[1]} before any step saves it`);
    }
    const err = s.expect?.error;
    if (err !== undefined && !codes.has(err)) fail(where, `step ${i + 1} expects error ${err}, which is not documented`);
    if (s.expect?.ok === false && err === undefined) fail(where, `step ${i + 1} expects a failure without naming the error`);
    if (s.save) saved.add(s.save);
  });
}

if (errors.length) {
  console.error(`Spec check failed (${errors.length}):\n- ` + errors.join('\n- '));
  process.exit(1);
}
console.log(`Spec OK: ${Object.keys(schemas).length} schemas, base config, ${files.length} conformance cases.`);
