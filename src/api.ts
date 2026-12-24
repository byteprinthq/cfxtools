import { http, useCurrentServerRequired } from '@pterodactyl/sdk';

export type Tone = 'good' | 'bad' | 'warn' | 'busy' | 'off';

export interface Warning { key: string; kind: 'bad' | 'warn' | 'note'; values: Record<string, string | number>; line: string | null }
export interface Overview {
    state: string; players: number | null; slots: number; build: number | null; recommended: number | null; key: boolean;
    onesync: 'on' | 'legacy' | 'off'; redm: boolean; txadmin: boolean; resources: number; ensured: number; warnings: Warning[];
}
export interface Resource {
    folder: string; category: string; path: string; old: boolean; title: string; version: string; author: string; about: string; needs: string[];
    ensured: boolean; place: number | null; ours: boolean | null; by: string | null; running: boolean | null; wrong: { key: string; other?: string }[];
}
export interface Copy { id: string; name: string; path: string; at: string }
export interface Resources {
    state: string; resources: Resource[]; categories: string[]; other: string[]; more: boolean; missing: string[];
    taken: boolean; starts: string[]; byHand: number; copies: Copy[]; trash: boolean; txadmin: boolean;
}
export interface Found {
    key: string; name: string; category: string; title: string; version: string; author: string; needs: string[]; files: number; bytes: number; exists: string | null;
}
export interface Job {
    id: string; kind: 'look' | 'set' | 'version'; status: 'running' | 'done' | 'failed' | 'ask';
    with?: { set?: string; channel?: string }; error?: string; values?: Record<string, string | number>;
    found?: Found[]; left?: string[]; added?: string[]; kept?: string[]; build?: number; wait?: boolean; starting?: boolean;
}
export interface Player { id: number; name: string; ping: number; identifiers: string[] }
export interface Ban { id: string; name: string; ids: string[]; reason: string; until: number; at: number; by: string }
export interface People {
    broken?: boolean;
    how: 'web' | 'console' | 'hidden' | 'none' | 'off'; players: Player[]; count: number | null; state: string;
    token: boolean; ours: boolean; bans: Ban[]; txadmin: boolean;
}
export interface Permissions {
    rules: { who: string; can: string; object: string; ours: boolean; allow: boolean }[];
    members: { who: string; name: string; group: string; ours: boolean }[];
    ours: boolean; txadmin: boolean;
}
export interface Versions {
    build: number | null; ends: string | null; channels: Record<string, { build: number; ends: string | null }> | null;
    previous: { build: number | null } | null; state: string; here: boolean; allowed: boolean; variable: string | null;
}
export interface SetInfo { id: string; home: string | null; licence: string | null; needs: string[]; ensure: string[]; fetches: boolean; there: boolean }

export function useApi() {
    const { uuid } = useCurrentServerRequired().attributes;
    const at = `/api/client/servers/${uuid}/extensions/cfxtools`;
    const long = { timeout: 90_000 };
    return {
        uuid,
        key: (...rest: string[]) => ['cfxtools', uuid, ...rest],
        get: async <T>(path: string) => (await http.get<T>(at + path, long)).data,
        post: async <T = unknown>(path: string, body: object = {}) => (await http.post<T>(at + path, body, long)).data,
        put: async <T = unknown>(path: string, body: object) => (await http.put<T>(at + path, body, long)).data,
        remove: async <T = unknown>(path: string) => (await http.delete<T>(at + path, long)).data,
    };
}

export type Say = (key: string, values?: Record<string, string | number>) => string;

/** Our refusals are a key with values; anything else gets one plain sentence. */
export function problem(t: Say, error: unknown): string {
    const answer = (error as { response?: { status?: number; data?: { error?: unknown; values?: Record<string, string | number> } } } | null)?.response;
    const key = answer?.data?.error;
    if (typeof key === 'string') return t(`errors.${key}`, answer?.data?.values);
    if (answer?.status === 403) return t('errors.right');
    if (answer?.status === 429) return t('errors.slow');
    return t(answer ? 'errors.node' : 'errors.offline_panel');
}
