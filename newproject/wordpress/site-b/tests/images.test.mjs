import test from 'node:test';
import assert from 'node:assert/strict';
import {staticImage} from '../src/images.mjs';
test('static images choose real candidates and preserve aspect ratio',()=>{
 const m={'bag.jpg':{width:800,height:1000,variants:[{file:'bag-320.webp',width:320},{file:'bag-800.webp',width:800}]}};
 assert.deepEqual(staticImage(m,'/assets/','bag.jpg','50vw'),{src:'/assets/bag-800.webp',srcSet:'/assets/bag-320.webp 320w, /assets/bag-800.webp 800w',sizes:'50vw',width:800,height:1000});
 assert.deepEqual(staticImage({},'/assets/','unknown.jpg','50vw'),{src:'/assets/unknown.jpg'});
});
