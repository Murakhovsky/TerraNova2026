import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createHash } from 'node:crypto';
import { gzipSync } from 'node:zlib';

const read = path => readFileSync(path, 'utf8');
const pkg = JSON.parse(read('package.json'));
const lock = JSON.parse(read('package-lock.json'));
assert.equal(pkg.dependencies.bootstrap, '5.3.8');
assert.equal(lock.packages['node_modules/bootstrap'].version, '5.3.8');
assert.ok(!Object.keys({...pkg.dependencies, ...pkg.devDependencies}).some(x => /@tabler\/core|apexcharts/.test(x)));
const base = read('symfony/templates/base.html.twig');
assert.equal((base.match(/vendor\/bootstrap\/dist\/css\/bootstrap\.min\.css/g)||[]).length,1);
const app = read('symfony/assets/app.js');
assert.equal((app.match(/import 'bootstrap';/g)||[]).length,1);
const sheet = read('symfony/assets/styles/app.css');
assert.equal((sheet.match(/workspace-visual\.css/g)||[]).length,1);
const css = read('symfony/assets/styles/workspace-visual.css');
assert.ok(css.includes('data-cos-visual="tabler"'));
assert.ok(!/@import\s|url\s*\(/.test(css),'No remote or vendor assets in skin CSS');
assert.ok(Buffer.byteLength(css)<=24*1024 && gzipSync(css).length<=5*1024,'Workspace CSS asset budget exceeded');
const shell = read('symfony/templates/experience/workspace_shell.html.twig');
assert.ok(shell.includes('cos_web_cabinet')&&shell.includes('cos_web_account_access'));
assert.equal((shell.match(/data-controller="workspace-shell"/g)||[]).length,1);
const references = {
  light: '56e9d7a58e02913eafccfb209ba21af06df4a826',
  dark: 'f77552483f285de03acdcdc24a753841fdc1c76e'
};
for(const [theme,expected] of Object.entries(references)){
  const image=readFileSync('symfony/assets/images/tabler-reference/'+theme+'.png');
  const sha=createHash('sha1').update('blob '+image.length+'\0').update(image).digest('hex');
  assert.equal(sha,expected,'Pinned Tabler screenshot changed: '+theme);
}
assert.ok(read('symfony/assets/images/tabler-reference/LICENSE.txt').includes('The Tabler Authors'));
console.log('COS Tabler visual source guard PASS: pinned references, scoped CSS, asset budget, no vendor runtime.');
