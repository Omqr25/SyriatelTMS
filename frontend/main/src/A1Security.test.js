// @vitest-environment node
import { expect, it } from 'vitest';
import { readFileSync, readdirSync } from 'node:fs';
import { join } from 'node:path';

const roots = ['src', '../guest/src'];
function sources(directory) {
  return readdirSync(directory, { withFileTypes: true }).flatMap(entry => {
    const path = join(directory, entry.name);
    if (entry.isDirectory()) return sources(path);
    return /\.[jt]sx?$/.test(path) && !/\.(test|spec)\./.test(path) ? [path] : [];
  });
}

it('ships no default login credentials in either frontend', () => {
  const files = roots.flatMap(sources);
  const matches = files.filter(file => {
    const code = readFileSync(file, 'utf8');
    return /training_team@syriatel\.test|["']12345678["']/.test(code)
      || (/login/i.test(file) && /defaultValue\s*=\s*["'][^"']+/.test(code));
  });
  expect(matches).toEqual([]);
});

it('keeps API responses and applicant data out of diagnostic console calls', () => {
  const matches = [];
  for (const root of roots) {
    for (const file of sources(root)) {
      const lines = readFileSync(file, 'utf8').split('\n');
      lines.forEach((line, index) => {
        if (/^\s*\/\//.test(line)) return;
        if (/console\.(log|debug|info|table)\s*\(/.test(line)
          || (/console\.(warn|error)\s*\(/.test(line) && /\b(applicant|applicants|trainee|response|data)\b/i.test(line))
          || (/\/(Api|hooks|services)\//i.test(file) && /console\.(warn|error)\s*\(/.test(line))) {
          matches.push(file + ':' + (index + 1));
        }
      });
    }
  }
  expect(matches).toEqual([]);
});
