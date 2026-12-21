const vm = require('vm'), fs = require('fs'), assert = require('assert');
const events=[];
let cookie='oz_tiktok_cart='+encodeURIComponent(JSON.stringify([{contents:[{content_id:'11',quantity:1,price:39}],value:39,currency:'AUD',content_type:'product'}]));
const document={addEventListener:()=>{},get cookie(){return cookie},set cookie(v){if(v.startsWith('oz_tiktok_cart=')) cookie='';}};
const window={fetch:async()=>({ok:true}),ttq:{track:(name,payload)=>events.push([name,payload])}, location:{origin:'http://localhost:8092'}};
vm.runInNewContext(fs.readFileSync(__dirname+'/../mu-plugins/oz-tiktok-pixel/cart.js','utf8'),{window,document,URL,JSON,decodeURIComponent});
(async()=>{await window.fetch('http://localhost:8092/wp-json/wc/store/v1/cart/add-item',{method:'POST'});assert.equal(events.length,1);assert.equal(events[0][0],'AddToCart');assert.equal(events[0][1].contents[0].content_id,'11');await window.fetch('http://localhost:8092/wp-json/wc/store/v1/cart/add-item',{method:'POST'});assert.equal(events.length,1);console.log('Immediate cart event and no duplicate passed');})().catch(e=>{console.error(e);process.exitCode=1});
