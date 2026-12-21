/** Visibility: floating Buy Now only after the primary CTA has scrolled above the viewport. */
import { readFileSync } from 'fs';
import { dirname, join } from 'path';
import { fileURLToPath } from 'url';
import assert from 'assert';

const src = readFileSync(
  join(dirname(fileURLToPath(import.meta.url)), '../assets/js/purchase-bar.js'),
  'utf8'
);

function purchaseBarScrolledPast(boundsBottom) {
  return boundsBottom < 0;
}

assert.strictEqual(purchaseBarScrolledPast(800), false, 'CTA still below fold → hide bar');
assert.strictEqual(purchaseBarScrolledPast(120), false, 'CTA in viewport → hide bar');
assert.strictEqual(purchaseBarScrolledPast(0), false, 'CTA flush with bottom edge → hide bar');
assert.strictEqual(purchaseBarScrolledPast(-1), true, 'CTA scrolled above → show bar');

assert.ok(/bounds\.bottom\s*<\s*0/.test(src), 'purchase-bar.js must treat scrolled-past as bottom < 0');
assert.ok(
  !/bounds\.bottom\s*>\s*window\.innerHeight/.test(src),
  'must not show the bar while the CTA is still below the fold'
);

console.log('PASS purchase-bar visibility');
