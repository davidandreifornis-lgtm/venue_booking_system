// "See more" modal helpers and the booking-editor diff (run: node tests/js/detail.test.mjs)
import assert from 'node:assert/strict';
import { splitMessage, commentCard, changeCard, bookingComments, bookingTeasers, kvGrid, bookingSections } from '../../components/detail-modal.js';
import { diffBooking } from '../../components/booking-editor.js';

let n = 0;
const t = (name, fn) => { fn(); n++; console.log('  ok  -', name); };

t('splitMessage pulls reasons and changes out of a notification', () => {
  const r = splitMessage('BK-1 was moved and updated because the venue is needed urgently. Changes: Venue: A → B; Date: x → y. Reason: Fire drill, sorry.');
  assert.match(r.lead, /^BK-1 was moved/);
  assert.deepEqual(r.parts.map((p) => p.label), ['Changes', 'Reason']);
  assert.equal(r.parts[1].text, 'Fire drill, sorry.');
});
t('splitMessage handles revision requests and plain text', () => {
  const r = splitMessage('Please revise VB-2026-0001: reduce the group size');
  assert.equal(r.parts[0].label, 'Comment');
  assert.equal(r.parts[0].text, 'reduce the group size');
  assert.deepEqual(splitMessage('Hello there').parts, []);
  assert.deepEqual(splitMessage('').parts, []);
});
t('commentCard escapes text, shows author and skips empty comments', () => {
  const html = commentCard({ author: 'Rosa Mendoza', tag: 'Reviewing Officer', text: '<b>hi</b>', tone: 'warn' });
  assert.match(html, /tone-warn/);
  assert.match(html, /&lt;b&gt;hi&lt;\/b&gt;/);
  assert.match(html, />RM</);
  assert.equal(commentCard({ author: 'X', text: '   ' }), '');
});
t('changeCard shows before/after and the reason as a comment', () => {
  const html = changeCard({ type: 'Override', action: 'Moved', changedBy: 'Rosa', statusBefore: 'Approved', statusAfter: 'Rescheduled', reason: 'CEO call', createdAt: '2026-12-10T03:00:00Z',
    changes: [{ label: 'Venue', old: 'Boardroom A', new: 'Training Hall' }, { label: 'Equipment / services', old: 'Projector', new: null }] });
  assert.match(html, /dm-old[^>]*>Boardroom A/);
  assert.match(html, /dm-new[^>]*>Training Hall/);
  assert.match(html, /dm-none">none/);
  assert.match(html, /Reason for override/);
});
t('changeCard explains edits with no field changes', () => {
  assert.match(changeCard({ type: 'Override', action: 'Cancelled', changedBy: 'R', changes: [] }), /was cancelled/);
  assert.match(changeCard({ type: 'Revision', action: 'Edited', changedBy: 'A', changes: [] }), /without changing/);
});
t('bookingComments collects every written note with a tone', () => {
  const c = bookingComments({ requesterName: 'Ana', additionalRequirements: 'Need ramp', managerNotes: 'ok', hrNotes: 'Approved', declineReason: '', status: 'Approved' });
  assert.deepEqual(c.map((x) => x.tag), ['Requester · special requirements', 'Manager', 'Reviewing Officer']);
});
t('bookingTeasers summarises sections', () => {
  const x = bookingTeasers({ requirements: [{ name: 'A' }, { name: 'B' }, { name: 'C' }], changeLog: [{}], statusHistory: [{ toStatus: 'Approved' }] });
  assert.match(x.equipment, /3 items: A, B \+1 more/);
  assert.equal(x.changes, '1 edit documented');
  assert.match(x.history, /latest: Approved/);
});
t('kvGrid marks missing values', () => assert.match(kvGrid([['Venue', null]]), /Not provided/));

const orig = { title: 'Sync', eventType: 'Meeting', purpose: 'p', attendees: 10, department: 'IT', venueName: 'A', date: '2026-12-20', startTime: '09:00:00', endTime: '11:00:00',
  requirements: [{ name: 'Projector', quantity: 1 }], additionalRequirements: '' };
const same = { title: 'Sync', eventType: 'Meeting', purpose: 'p', attendees: '10', departmentName: 'IT', venueName: 'A', date: '2026-12-20', startTime: '09:00', endTime: '11:00',
  requirements: [{ name: 'Projector', quantity: 1 }], additionalRequirements: '' };
t('diffBooking finds nothing when nothing changed', () => assert.deepEqual(diffBooking(orig, same), []));
t('diffBooking lists every changed field in order', () => {
  const d = diffBooking(orig, { ...same, attendees: 25, venueName: 'B', startTime: '13:00', endTime: '15:00', requirements: [{ name: 'Projector', quantity: 2 }, { name: 'Mic', quantity: 1 }] });
  assert.deepEqual(d.map((x) => x.key), ['attendees', 'venue', 'time', 'equipment']);
  assert.equal(d[3].new, 'Mic, Projector ×2');
  assert.equal(d[2].old, '09:00–11:00');
});
t('bookingSections can return just one section', () => {
  const b = { requesterName: 'Ana', statusHistory: [{ toStatus: 'Approved', changedAt: '2030-01-01T00:00:00Z' }], requirements: [] };
  const people = bookingSections(b, 'people');
  assert.match(people, /data-sec="people"/);
  assert.doesNotMatch(people, /data-sec="history"|data-sec="overview"/);
  assert.match(bookingSections(b, 'history'), /data-sec="history"/);
  assert.match(bookingSections(b), /data-sec="overview"[\s\S]*data-sec="history"/);
});
console.log(`\n${n} tests passed`);
