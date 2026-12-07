'use strict';

const assert = require('assert');
const { CRDTEngine, computeDiff } = require('../public/assets/js/crdt_lseq.js');

// 1. Concurrent inserts at index 0 by Alice & Bob converge regardless of delivery order
{
  const alice = new CRDTEngine('Alice', 4);
  const bob = new CRDTEngine('Bob', 4);

  const opsA = [
    alice.localInsert('A', 0),
    alice.localInsert('B', 1),
  ];
  const opsB = [
    bob.localInsert('1', 0),
    bob.localInsert('2', 1),
  ];

  // Reverse delivery order on Charlie
  const charlie = new CRDTEngine('Charlie', 4);
  bob.applyRemoteOp(opsA[0]);
  bob.applyRemoteOp(opsA[1]);

  alice.applyRemoteOp(opsB[1]); // out of order
  alice.applyRemoteOp(opsB[0]);

  charlie.applyRemoteOp(opsB[0]);
  charlie.applyRemoteOp(opsA[1]);
  charlie.applyRemoteOp(opsB[1]);
  charlie.applyRemoteOp(opsA[0]);

  assert.strictEqual(alice.getText(), bob.getText(), 'Alice and Bob must converge');
  assert.strictEqual(alice.getText(), charlie.getText(), 'Charlie must converge with out-of-order ops');
  assert.strictEqual(alice.getText().length, 4);
}

// 2. Duplicate / Tombstone delete idempotency
{
  const alice = new CRDTEngine('Alice', 4);
  const bob = new CRDTEngine('Bob', 4);

  const ins1 = alice.localInsert('X', 0);
  const ins2 = alice.localInsert('Y', 1);
  bob.applyRemoteOp(ins1);
  bob.applyRemoteOp(ins2);

  const delA = alice.localDelete(0);
  const delB = bob.localDelete(0);

  // Apply duplicate & cross deletes
  assert.strictEqual(alice.applyRemoteOp(ins1), false, 'Duplicate insert must be ignored');
  assert.strictEqual(alice.applyRemoteOp(delB), false, 'Concurrent delete on already deleted atom must be ignored');
  assert.strictEqual(bob.applyRemoteOp(delA), false, 'Symmetric concurrent delete ignored');

  assert.strictEqual(alice.getText(), 'Y');
  assert.strictEqual(bob.getText(), 'Y');
}

// 3. Base snapshot seeding + subsequent concurrent edits + computeDiff
{
  const seed = 'def hello():\n    print("Hi")';
  const a = new CRDTEngine('Alice', 4);
  const b = new CRDTEngine('Bob', 4);
  a.loadBaseSnapshot(seed);
  b.loadBaseSnapshot(seed);
  assert.strictEqual(a.getText(), seed);
  assert.strictEqual(b.getText(), seed);

  const opA = a.localInsert('!', seed.length - 2);
  const opB = b.localDelete(4); // delete 'h' in hello

  const resB = b.applyRemoteOpWithInfo(opA);
  const resA = a.applyRemoteOpWithInfo(opB);
  assert.strictEqual(resB.applied, true);
  assert.strictEqual(resA.applied, true);
  assert.strictEqual(a.getText(), b.getText(), 'Seeded engines must converge after edits');

  const diff = computeDiff('hello world', 'hello CodeSync world');
  assert.strictEqual(diff.index, 6);
  assert.strictEqual(diff.deleteCount, 0);
  assert.strictEqual(diff.insertText, 'CodeSync ');
}

console.log('[OK] All JS CRDT LSEQ unit tests passed!');
