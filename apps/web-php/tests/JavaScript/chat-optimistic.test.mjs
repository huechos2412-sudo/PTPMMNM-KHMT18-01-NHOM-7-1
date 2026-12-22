import test from 'node:test';
import assert from 'node:assert/strict';
import {
    getCommentMutationId,
    getExponentialBackoffDelay,
    getPollingDelay,
    reconcileCommentNode,
} from '../../public/js/chat-optimistic.js';

test('poll and push retries use jittered exponential backoff with a 30 second cap', () => {
    assert.equal(getExponentialBackoffDelay(1, () => 0.5), 2000);
    assert.equal(getExponentialBackoffDelay(2, () => 0.5), 4000);
    assert.equal(getExponentialBackoffDelay(3, () => 0.5), 8000);
    assert.equal(getExponentialBackoffDelay(5, () => 0.5), 30000);
    assert.equal(getExponentialBackoffDelay(5, () => 1), 30000);
});

test('a detached moderation menu retains the target comment id on its form', () => {
    const form = {
        dataset: { mutationCommentId: '42' },
        closest() {
            return null;
        },
    };

    assert.equal(getCommentMutationId(form), 42);
});

test('mutation forms can resolve the comment id from their enclosing comment', () => {
    const form = {
        dataset: {},
        closest() {
            return { dataset: { commentId: '84' } };
        },
    };

    assert.equal(getCommentMutationId(form), 84);
});

test('polling reuses the optimistic node and assigns the server comment id', () => {
    const optimistic = {
        dataset: { clientTempId: 'temp-1' },
        remove() {
            this.removed = true;
        },
    };

    const result = reconcileCommentNode(null, optimistic, 84);

    assert.equal(result, optimistic);
    assert.equal(result.dataset.commentId, '84');
    assert.equal('clientTempId' in result.dataset, false);
});

test('a server comment already rendered by polling removes its optimistic duplicate', () => {
    const existing = { dataset: { commentId: '84' } };
    const optimistic = {
        dataset: { clientTempId: 'temp-1' },
        remove() {
            this.removed = true;
        },
    };

    const result = reconcileCommentNode(existing, optimistic, 84);

    assert.equal(result, existing);
    assert.equal(optimistic.removed, true);
});

test('polling remains active at a short interval when push is unavailable', () => {
    assert.equal(getPollingDelay(false, false), 3000);
    assert.equal(getPollingDelay(false, true), 4000);
    assert.equal(getPollingDelay(true, false), 30000);
});
