// Pure-logic tests for the availability picker (run: node tests/js/availability.test.mjs)
import assert from 'node:assert/strict';
import { computeSlots, durationChoices, freeHoursInRange, fmtDuration, toMin, toHHMM } from '../../components/availability-picker.js';

const cfg = { opens: '08:00', closes: '17:00', stepMinutes: 30, bufferMinutes: 30, minDuration: 30, maxDuration: 480 };
const state = (rows, hhmm) => rows.find((r) => r.t === toMin(hhmm))?.state;
let n = 0;
const t = (name, fn) => { fn(); n++; console.log('  ok  -', name); };

t('empty day: every slot is free; last slot can end at closing time', () => {
  const rows = computeSlots(cfg, { open: '08:00', close: '17:00' });
  assert.equal(rows.length, 18);
  assert.ok(rows.every((r) => r.state === 'free'));
  assert.equal(rows.at(-1).maxEnd, toMin('17:00'));
});

t('a booking blocks its slots, and the buffer blocks the neighbours', () => {
  const rows = computeSlots(cfg, { open: '08:00', close: '17:00' }, [{ start: '10:00', end: '11:00' }]);
  assert.equal(state(rows, '10:00'), 'booked');
  assert.equal(state(rows, '10:30'), 'booked');
  assert.equal(state(rows, '11:00'), 'buffer', 'gap after a booking');
  assert.equal(state(rows, '11:30'), 'free');
  assert.equal(state(rows, '09:30'), 'buffer', 'a booking starting at 09:30 would end inside the gap before 10:00');
  assert.equal(state(rows, '09:00'), 'free');
  assert.equal(rows.find((r) => r.t === toMin('09:00')).maxEnd, toMin('09:30'), 'must stop 30 min before the next booking');
});

t('blocked periods block without a buffer', () => {
  const rows = computeSlots(cfg, { open: '08:00', close: '17:00' }, [], [{ start: '12:00', end: '13:00' }]);
  assert.equal(state(rows, '12:00'), 'blackout');
  assert.equal(state(rows, '12:30'), 'blackout');
  assert.equal(state(rows, '13:00'), 'free');
  assert.equal(rows.find((r) => r.t === toMin('11:00')).maxEnd, toMin('12:00'));
});

t('closed day and venue-specific hours mark slots as off', () => {
  const closed = computeSlots(cfg, { open: '08:00', close: '17:00', closed: true });
  assert.ok(closed.every((r) => r.state === 'off'));
  const narrow = computeSlots(cfg, { open: '09:00', close: '15:00' });
  assert.equal(state(narrow, '08:00'), 'off');
  assert.equal(state(narrow, '09:00'), 'free');
  assert.equal(state(narrow, '15:00'), 'off');
  assert.equal(state(narrow, '14:30'), 'free');
});

t('today: slots that already started are not offered', () => {
  const rows = computeSlots(cfg, { open: '08:00', close: '17:00' }, [], [], [], { isToday: true, nowMin: toMin('10:10') });
  assert.equal(state(rows, '10:00'), 'past');
  assert.equal(state(rows, '10:30'), 'free');
});

t('pending requests only annotate, they never block', () => {
  const rows = computeSlots(cfg, { open: '08:00', close: '17:00' }, [], [], [{ start: '09:00', end: '10:00' }]);
  assert.equal(state(rows, '09:00'), 'free');
  assert.equal(rows.find((r) => r.t === toMin('09:00')).pending, true);
  assert.equal(rows.find((r) => r.t === toMin('11:00')).pending, false);
});

t('duration choices respect step, min, max and the latest end', () => {
  assert.deepEqual(durationChoices(cfg, toMin('09:00'), toMin('10:30')), [30, 60, 90]);
  assert.deepEqual(durationChoices({ ...cfg, minDuration: 60 }, toMin('09:00'), toMin('11:00')), [60, 90, 120]);
  assert.deepEqual(durationChoices({ ...cfg, maxDuration: 60 }, toMin('09:00'), toMin('17:00')), [30, 60]);
  assert.deepEqual(durationChoices(cfg, toMin('16:30'), toMin('17:00')), [30]);
});

t('hourly step grids work too', () => {
  const rows = computeSlots({ ...cfg, stepMinutes: 60, minDuration: 60, bufferMinutes: 0 }, { open: '08:00', close: '12:00' }, [{ start: '09:00', end: '10:00' }]);
  assert.equal(state(rows, '08:00'), 'free');
  assert.equal(state(rows, '09:00'), 'booked');
  assert.equal(state(rows, '10:00'), 'free');
});

t('free hours skips closed days', () => {
  const days = { '2030-01-07': { open: '08:00', close: '12:00' }, '2030-01-08': { open: '08:00', close: '12:00', closed: true } };
  const h = freeHoursInRange({ ...cfg, bufferMinutes: 0 }, days, [{ date: '2030-01-07', start: '08:00', end: '09:00' }], '2030-01-07', '2030-01-08');
  assert.equal(h, 3);
});

t('formatting helpers', () => {
  assert.equal(fmtDuration(30), '30 min');
  assert.equal(fmtDuration(60), '1 hr');
  assert.equal(fmtDuration(90), '1 hr 30 min');
  assert.equal(fmtDuration(120), '2 hrs');
  assert.equal(toHHMM(545), '09:05');
});

console.log(`\n${n} availability tests passed`);
