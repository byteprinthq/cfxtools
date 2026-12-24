// Player identifiers. The kinds that can be chosen, and how one that cannot is shown (tests/here.mjs).
export const kinds = ['license', 'fivem', 'steam', 'license2', 'xbl', 'live'];

/** The number of an identifier of a kind we do not offer, as it may stand in a server.cfg; else null. */
export function otherNumber(id: string): string | null {
    const [, kind = '', value = ''] = /^(?:identifier\.)?([a-z0-9]+):(.+)$/.exec(id) ?? [];

    return kind && kind !== 'ip' && !kinds.includes(kind) ? value : null;
}

/** What is filled in when a player who is online is chosen: the licence, else the first kind we offer. */
export function chosen(identifiers: string[]): [string, string] | null {
    const one = identifiers.find((id) => id.startsWith('license:')) ?? identifiers.find((id) => kinds.includes(id.split(':')[0]!));
    const [kind = '', value = ''] = one?.split(':') ?? [];

    return value ? [kind, value] : null;
}
