import test from 'node:test';
import assert from 'node:assert/strict';
import {
    getAvatarColor,
    getCommentMutationId,
    getExponentialBackoffDelay,
    getPollingDelay,
    isTransientPollingError,
    reconcileCommentNode,
    shouldShowPollingWarning,
} from '../../public/js/chat-optimistic.js';

test('exponential backoff is jittered and capped at 30 seconds by default', () => {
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
    assert.equal(getPollingDelay(false, false), 2000);
    assert.equal(getPollingDelay(true, false), 2000);
    assert.equal(getPollingDelay(false, true), 10000);
    assert.equal(getPollingDelay(true, true), 15000);
});

test('only network, rate-limit, timeout, and server failures grow polling backoff', () => {
    assert.equal(isTransientPollingError(new TypeError('offline')), true);
    assert.equal(isTransientPollingError({ name: 'AbortError' }), true);
    assert.equal(isTransientPollingError({ httpStatus: 429 }), true);
    assert.equal(isTransientPollingError({ httpStatus: 503 }), true);
    assert.equal(isTransientPollingError({ httpStatus: 404 }), false);
    assert.equal(isTransientPollingError({ httpStatus: 419 }), false);
});

test('polling warning waits for two consecutive transient failures', () => {
    assert.equal(shouldShowPollingWarning(0), false);
    assert.equal(shouldShowPollingWarning(1), false);
    assert.equal(shouldShowPollingWarning(2), true);
    assert.equal(shouldShowPollingWarning(3), true);
});

test('avatar color is deterministic by user id and falls back cleanly for guests', () => {
    assert.equal(getAvatarColor(4, 'Viewer One'), 'hsl(229 42% 38%)');
    assert.equal(getAvatarColor(4, 'Renamed User'), 'hsl(229 42% 38%)');
    assert.equal(getAvatarColor(null, 'Khách'), getAvatarColor(null, 'Khách'));
    assert.match(getAvatarColor(null, 'Khách'), /^hsl\(\d+ 42% 38%\)$/);
});
