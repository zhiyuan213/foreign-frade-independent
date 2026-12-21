import {test} from 'node:test';
import assert from 'node:assert/strict';
import {canPurchase,normalizeQuantity} from '../src/purchase.mjs';
test('missing, unavailable and unpriced products cannot be purchased',()=>{for(const p of [null,{}, {id:2,available:false,price:'10'},{id:2,available:true,price:''}]) assert.equal(canPurchase(p),false); assert.equal(canPurchase({id:2,available:true,price:'0'}),true);});
test('quantity stays an integer within stock bounds',()=>{assert.equal(normalizeQuantity('bad',5),1);assert.equal(normalizeQuantity(9,3),3);assert.equal(normalizeQuantity(-1,5),1);assert.equal(normalizeQuantity(2.8,5),2);});
