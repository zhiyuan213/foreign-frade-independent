const vm=require('vm'),fs=require('fs'),assert=require('assert');const events=[];
let document={cookie:'',addEventListener:()=>{}};
const window={location:{origin:'http://localhost:8092'},ttq:{track:(name,p)=>events.push([name,p])},fetch:async(url,init)=>({ok:true,clone:()=>({json:async()=>({items:[{id:JSON.parse(init.body).id,prices:{price:'3900',currency_minor_unit:2,currency_code:'AUD'}}]})})})};
vm.runInNewContext(fs.readFileSync(__dirname+'/../mu-plugins/oz-tiktok-pixel/cart.js','utf8'),{window,document,URL,JSON,decodeURIComponent});
(async()=>{await Promise.all([11,12].map(id=>window.fetch('http://localhost:8092/wp-json/wc/store/v1/cart/add-item',{method:'POST',body:JSON.stringify({id,quantity:1})})));assert.equal(events.length,2);assert.deepEqual(events.map(e=>e[1].contents[0].content_id).sort(),['11','12']);assert(!JSON.stringify(events).includes('content_name'));console.log('Concurrent cart events passed');})().catch(e=>{console.error(e);process.exitCode=1});
