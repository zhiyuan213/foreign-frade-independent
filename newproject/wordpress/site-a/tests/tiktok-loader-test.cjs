const vm = require('vm');
const assert = require('assert');
const http = require('http');
http.get('http://localhost:8092/product/kamagra-oral-jelly-1-box/', response => {
  let html = ''; response.on('data', c => html += c); response.on('end', () => {
    const script = html.match(/<script>(!function\(w,d,t\).*?)<\/script>/s);
    assert(script, 'pixel loader absent');
    const inserted = [];
    const document = {createElement: () => ({}), getElementsByTagName: () => [{parentNode: {insertBefore: n => inserted.push(n)}}]};
    const window = {};
    vm.runInNewContext(script[1], {window, document, Date});
    const id = 'DC4P8BRC77U205ON87TG';
    assert(window.ttq._i[id]);
    assert(window.ttq._t[id] && window.ttq._o[id]);
    assert(inserted[0].src.includes('sdkid=' + id));
    assert.strictEqual(window.ttq[0][0], 'page');
    console.log('Pixel loader executed locally with configured ID; network request intercepted');
  });
}).on('error', e => { console.error(e); process.exitCode = 1; });
