// Pure helpers of the native booking widget (assets/front/js/titan-native-booking.js). Scheduled #46, #47.
'use strict';
const test = require('node:test');
const assert = require('node:assert');
const w = require('../../assets/front/js/titan-native-booking.js');

test('time labels read the location time carried in the slot', () => {
  assert.strictEqual(w.timeLabel('2026-12-29T09:00:00+11:00'), '9:00 am');
  assert.strictEqual(w.timeLabel('2026-12-29T12:30:00+11:00'), '12:30 pm');
  assert.strictEqual(w.timeLabel('2026-12-29T00:15:00+11:00'), '12:15 am');
  assert.strictEqual(w.timeLabel('2026-12-29T17:45:00+10:00'), '5:45 pm');
  assert.strictEqual(w.timeLabel('nonsense'), '');
});

test('staff picker lists only staff who offer the service', () => {
  const cat = { staff: [{ id: 1, service_ids: [10, 11] }, { id: 2, service_ids: [11] }, { id: 3 }] };
  assert.deepStrictEqual(w.staffFor(cat, '10').map((s) => s.id), [1]);
  assert.deepStrictEqual(w.staffFor(cat, 11).map((s) => s.id), [1, 2]);
  assert.deepStrictEqual(w.staffFor(null, 11), []);
});

test('prices show only when set', () => {
  assert.strictEqual(w.price({ price_cents: 9900, currency: 'AUD' }), 'AUD 99.00');
  assert.strictEqual(w.price({ price_cents: 0, currency: 'AUD' }), '');
});

test('idempotency keys are random and fit the API pattern', () => {
  const a = w.key('hold');
  const b = w.key('hold');
  assert.notStrictEqual(a, b);
  assert.match(a, /^[A-Za-z0-9._:-]{8,100}$/);
});

test('error answers become plain messages', () => {
  assert.match(w.message(409, { error: 'slot_unavailable' }), /just been taken/);
  assert.match(w.message(409, { error: 'hold_invalid' }), /expired/);
  assert.match(w.message(429, {}), /Too many attempts/);
  assert.match(w.message(500, {}), /Something went wrong/);
});
