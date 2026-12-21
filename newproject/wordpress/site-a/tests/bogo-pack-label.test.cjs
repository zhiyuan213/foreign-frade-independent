const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const root = path.join(__dirname, '..');
const manifest = JSON.parse(fs.readFileSync(path.join(root, 'build/.vite/manifest.json')));
const source = fs.readFileSync(path.join(root, 'build', manifest['src/wordpress.tsx'].file), 'utf8');
const match = source.match(/onClick:\(\)=>r\(e\.id\),children:\[(.*?pack-free`.*?),e\.badge&&/);
assert.ok(match, '套餐赠送标签渲染表达式存在');
const render = new Function('d', 'e', 'x', `return ${match[1]}`);
const x = { jsx: (tag, props) => ({ tag, ...props }) };
for (const id of ['1', '2', '3']) {
  const pack = { id, boxes: Number(id) * 2 };
  assert.ok(!render({ offerEnd: 0 }, pack, x), '活动关闭时不显示赠送标签');
  assert.equal(render({ offerEnd: 1 }, pack, x).children, `${id} FREE`);
}
console.log('买一送一套餐标签测试通过');
