// Approval progress logic (run: node tests/js/progress.test.mjs)
import assert from 'node:assert/strict';
import { approvalSteps } from '../../components/timeline.js';

let n = 0;
const t = (name, fn) => { fn(); n++; console.log('  ok  -', name); };
const h = (id, from, to, by, at, reason = '') => ({ historyId: id, fromStatus: from, toStatus: to, changedByName: by, changedAt: at, reason });
const states = (b) => approvalSteps(b).map((s) => `${s.key}:${s.state}`).join(' ');

t('employee, waiting for manager', () => {
  const b = { status: 'Pending Manager Validation', requesterName: 'Ana', departmentManager: 'Mia', createdAt: '2030-01-01T01:00:00Z',
    statusHistory: [h(1, null, 'Pending Manager Validation', 'Ana', '2030-01-01T01:00:00Z', 'Submitted')] };
  assert.equal(states(b), 'submit:done manager:current final:pending outcome:pending');
  assert.match(approvalSteps(b)[1].meta, /Mia/);
});

t('employee, validated, waiting for the Reviewing Officer', () => {
  const b = { status: 'Pending HR Decision', requesterName: 'Ana', statusHistory: [
    h(1, null, 'Pending Manager Validation', 'Ana', '2030-01-01T01:00:00Z'),
    h(2, 'Pending Manager Validation', 'Pending HR Decision', 'Mia', '2030-01-02T01:00:00Z', 'Looks fine')] };
  assert.equal(states(b), 'submit:done manager:done final:current outcome:pending');
  assert.equal(approvalSteps(b)[1].actor, 'Mia');
  assert.equal(approvalSteps(b)[1].note, 'Looks fine');
});

t('employee, approved: every step done with actors', () => {
  const b = { status: 'Approved', statusHistory: [
    h(1, null, 'Pending Manager Validation', 'Ana', '2030-01-01T01:00:00Z'),
    h(2, 'Pending Manager Validation', 'Pending HR Decision', 'Mia', '2030-01-02T01:00:00Z'),
    h(3, 'Pending HR Decision', 'Approved', 'Rey', '2030-01-03T01:00:00Z', 'ok')] };
  assert.equal(states(b), 'submit:done manager:done final:done outcome:done');
  assert.equal(approvalSteps(b)[2].actor, 'Rey');
  assert.equal(approvalSteps(b)[3].name, 'Approved');
});

t('manager rejection stops the flow', () => {
  const b = { status: 'Rejected by Manager', statusHistory: [
    h(1, null, 'Pending Manager Validation', 'Ana', '2030-01-01T01:00:00Z'),
    h(2, 'Pending Manager Validation', 'Rejected by Manager', 'Mia', '2030-01-02T01:00:00Z', 'No budget')] };
  assert.equal(states(b), 'submit:done manager:rejected final:skipped outcome:rejected');
  assert.equal(approvalSteps(b)[1].note, 'No budget');
});

t('manager booking has no manager step', () => {
  const b = { status: 'Pending HR Decision', statusHistory: [h(1, null, 'Pending HR Decision', 'Mia', '2030-01-01T01:00:00Z', 'Submitted by Manager (manager stage skipped)')] };
  assert.equal(states(b), 'submit:done final:current outcome:pending');
});

t('employee without a manager: step shown as skipped', () => {
  const b = { status: 'Pending HR Decision', statusHistory: [h(1, null, 'Pending HR Decision', 'Ana', '2030-01-01T01:00:00Z', 'Submitted — no active department manager; escalated to Reviewing Officer')] };
  assert.equal(states(b), 'submit:done manager:skipped final:current outcome:pending');
});

t('declined by the Reviewing Officer', () => {
  const b = { status: 'Declined', statusHistory: [h(1, null, 'Pending HR Decision', 'Rey', '2030-01-01T01:00:00Z'), h(2, 'Pending HR Decision', 'Declined', 'Sol', '2030-01-02T01:00:00Z', 'Room closed')] };
  assert.equal(states(b), 'submit:done final:rejected outcome:rejected');
});

t('reschedule proposed and accepted', () => {
  const base = [h(1, null, 'Pending HR Decision', 'Rey', '2030-01-01T01:00:00Z'), h(2, 'Pending HR Decision', 'Reschedule Proposed', 'Sol', '2030-01-02T01:00:00Z')];
  assert.equal(states({ status: 'Reschedule Proposed', statusHistory: base }), 'submit:done final:current outcome:current');
  const done = { status: 'Rescheduled', statusHistory: [...base, h(3, 'Reschedule Proposed', 'Rescheduled', 'Rey', '2030-01-03T01:00:00Z')] };
  assert.equal(approvalSteps(done).at(-1).name, 'Rescheduled');
  assert.equal(approvalSteps(done).at(-1).state, 'done');
});

t('cancelled before a decision', () => {
  const b = { status: 'Cancelled', cancelReason: 'Changed plans', statusHistory: [h(1, null, 'Pending Manager Validation', 'Ana', '2030-01-01T01:00:00Z'), h(2, 'Pending Manager Validation', 'Cancelled', 'Ana', '2030-01-02T01:00:00Z')] };
  assert.equal(states(b), 'submit:done manager:skipped final:skipped outcome:skipped');
});

console.log(`\n${n} progress tests passed`);
