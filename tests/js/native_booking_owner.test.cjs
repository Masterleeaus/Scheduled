// Pure helpers of the owner booking screen (assets/user/js/titan-native-owner.js). Scheduled #46, #47.
'use strict';
const test = require('node:test');
const assert = require('node:assert');
const o = require('../../assets/user/js/titan-native-owner.js');

test('booking times read in the location time', () => {
  assert.strictEqual(o.when('2026-12-29T09:00:00+11:00'), 'Tue 29 Dec, 9:00 am');
  assert.strictEqual(o.when('2027-04-04T14:30:00+10:00'), 'Sun 4 Apr, 2:30 pm');
  assert.strictEqual(o.when(''), '');
});

test('prices typed in dollars become whole cents', () => {
  assert.strictEqual(o.cents('99'), 9900);
  assert.strictEqual(o.cents('99.5'), 9950);
  assert.strictEqual(o.cents('0.05'), 5);
  assert.strictEqual(o.cents(''), 0);
  assert.strictEqual(o.cents('-1'), null);
  assert.strictEqual(o.cents('1e3'), null);
  assert.strictEqual(o.cents('9.999'), null);
});

test('weekly hours round-trip between the table and the API', () => {
  const api = [{ location_id: 2, iso_weekday: 1, opens: '09:00', closes: '17:00' }, { location_id: 3, iso_weekday: 2, opens: '08:00', closes: '12:00' }];
  const rows = o.rows(api, '2');
  assert.deepStrictEqual(rows[0], { opens: '09:00', closes: '17:00' });
  assert.deepStrictEqual(rows[1], { opens: '', closes: '' });
  assert.strictEqual(rows.length, 7);
  assert.deepStrictEqual(o.hours(rows), [{ iso_weekday: 1, opens: '09:00', closes: '17:00' }]);
});

test('errors become plain messages', () => {
  assert.match(o.message(409, { error: 'version_conflict' }), /changed since you loaded it/);
  assert.match(o.message(403, { error: 'central_session_required' }), /Titan Central/);
  assert.match(o.message(422, { error: 'invalid_request', message: 'name is required' }), /name is required/);
});
