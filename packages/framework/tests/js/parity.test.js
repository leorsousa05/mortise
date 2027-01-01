// The cases of LiveOpsTest.php, as the browser runs them.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import * as ops from '../../resources/live/ops.js';

const script = fileURLToPath(new URL('compile.php', import.meta.url));
const cases = JSON.parse(execFileSync(process.env.PHP || 'php', [script], { encoding: 'utf8' }));

test('PHP and JavaScript give the same results', () => {
  const wrong = [];
  for (const { url, code, codeJs, doJs, values = {}, expect } of cases) {
    const names = Object.keys(values);
    const got = url !== undefined
      ? String(ops.safeUrl(url))
      : new Function('ops', ...names.map((name) => `l_${name}`), `${doJs}return ops.print(${codeJs});`)(ops, ...names.map((name) => values[name]));
    if (got !== expect) wrong.push({ case: url ?? code, expect, got });
  }
  assert.deepEqual(wrong, []);
});
