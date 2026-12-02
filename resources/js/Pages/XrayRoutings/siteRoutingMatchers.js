const sortableMatchers = ['domain', 'ip', 'protocol'];

export function sortMatcherValues(key, values) {
    if (!sortableMatchers.includes(key) || !Array.isArray(values) || !values.every((value) => typeof value === 'string')) {
        return values;
    }

    return [...values].sort((left, right) => {
        const a = left.toLowerCase();
        const b = right.toLowerCase();
        if (a === b) return 0;
        return a < b ? -1 : 1;
    });
}
