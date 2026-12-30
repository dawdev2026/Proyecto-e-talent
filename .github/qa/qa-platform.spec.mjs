// Valida el registro de una revisión humana local. Sin navegador, red ni credenciales.
import {readFileSync} from 'node:fs';
import {createHash} from 'node:crypto';
import {strict as assert} from 'node:assert';

const [file, sha, receipt] = process.argv.slice(2);
try {
  assert.match(sha, /^[0-9a-f]{40}$/);
  const qa = JSON.parse(readFileSync(file, 'utf8'));
  const raw = readFileSync(receipt);
  const deploy = JSON.parse(raw);
  assert.equal(deploy.environment, 'qa');
  assert.equal(deploy.sha, sha);
  assert.equal(deploy.endpoint, 200);
  assert.equal(deploy.status, 'deployed');
  assert.equal(qa.deployment_sha256, createHash('sha256').update(raw).digest('hex'));
  assert.equal(qa.environment, 'qa');
  assert.equal(qa.browser, 'Codex');
  assert.equal(qa.sha, sha);
  assert.equal(qa.complete, true);
  assert.equal(qa.blockers, 0);
  assert.ok(Array.isArray(qa.tests));
  const required = new Set(['login', 'authenticated', 'session', 'permissions',
    'functional', 'keyboard', 'focus', 'labels', 'contrast', 'responsive', 'downloads']);
  const seen = new Set();
  for (const test of qa.tests) {
    assert.ok(typeof test.id === 'string' && !seen.has(test.id));
    seen.add(test.id);
    assert.ok(typeof test.observation === 'string' && test.observation.trim().length >= 10);
    assert.ok(test.status === 'passed' || (test.id === 'downloads' && test.status === 'not-applicable'));
    required.delete(test.id);
  }
  assert.equal(required.size, 0);
  console.log('PASS  Registro de QA local vinculado al despliegue revisado.');
} catch {
  console.error('FAIL  Registro de QA incompleto, fallido o de otra versión.');
  process.exitCode = 1;
}
