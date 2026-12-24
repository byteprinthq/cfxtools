// The question "does this server get the page", apart from the panel so that it can be tried alone (tests/here.mjs).
export type Here = { fits: boolean; unknown?: boolean };

export function hereQuery(uuid: string | undefined, ask: () => Promise<{ fits: boolean }>) {
    return {
        queryKey: ['cfxtools', uuid ?? '', 'here'],
        queryFn: async (): Promise<Here> => {
            try {
                return await ask();
            } catch (error) {
                const status = (error as { response?: { status?: number } }).response?.status;
                // "Not yours" and "not there" are answers. Anything else is not, and is asked again.
                return status === 403 || status === 404 ? { fits: false } : { fits: false, unknown: true };
            }
        },
        initialData: uuid ? undefined : ({ fits: false } as Here),
        // Without a server there is nothing to ask, later neither.
        staleTime: ({ state }: { state: { data?: Here } }) => (!uuid ? Infinity : state.data?.unknown ? 5000 : 300_000),
        // A mounted menu entry is not mounted again, so only this asks a failed question again: 5 s, 10 s, then once a minute at most.
        refetchInterval: ({ state }: { state: { data?: Here; dataUpdateCount: number } }) =>
            state.data?.unknown ? Math.min(60_000, 5000 * 2 ** Math.max(0, state.dataUpdateCount - 1)) : (false as const),
        retry: false,
    };
}
