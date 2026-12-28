export function getCommentMutationId(form) {
    const rawId = form?.dataset?.mutationCommentId
        || form?.closest?.('[data-comment-id]')?.dataset?.commentId;
    const commentId = Number(rawId);

    return Number.isSafeInteger(commentId) && commentId > 0 ? commentId : null;
}

export function getExponentialBackoffDelay(attempt, random = Math.random) {
    const retryAttempt = Math.min(5, Math.max(1, Math.floor(Number(attempt) || 1)));
    const ceiling = Math.min(30000, 2000 * (2 ** (retryAttempt - 1)));
    const randomFraction = Math.min(1, Math.max(0, Number(random()) || 0));

    return Math.min(30000, Math.round(ceiling * (0.8 + randomFraction * 0.4)));
}

export function isTransientPollingError(error) {
    const status = Number(error?.httpStatus);

    return error instanceof TypeError
        || error?.name === 'AbortError'
        || status === 429
        || (status >= 500 && status <= 599);
}

export function reconcileCommentNode(existingNode, optimisticNode, commentId) {
    if (existingNode && optimisticNode && existingNode !== optimisticNode) {
        optimisticNode.remove();
        return existingNode;
    }

    const node = existingNode || optimisticNode;
    if (!node) return null;

    node.dataset.commentId = String(commentId);
    delete node.dataset.clientTempId;
    return node;
}

export function getPollingDelay(pushConnected, pageHidden) {
    if (pageHidden) return pushConnected ? 15000 : 10000;
    return 2000;
}

export function shouldShowPollingWarning(consecutiveFailures) {
    return Math.max(0, Number(consecutiveFailures) || 0) >= 2;
}

export function getAvatarColor(authorId, authorName = '') {
    const id = Number(authorId);
    if (Number.isSafeInteger(id) && id > 0) {
        const hue = ((id * 137) + 41) % 360;
        return `hsl(${hue} 42% 38%)`;
    }

    const seed = String(authorName || '').trim();
    let hash = 0;
    for (const character of seed) {
        hash = ((hash * 31) + character.codePointAt(0)) & 0x7fffffff;
    }

    return `hsl(${hash % 360} 42% 38%)`;
}
