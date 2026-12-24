import { Input, toast, useServerPermission, Switch } from '@pterodactyl/sdk';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { ChevronDown, ChevronUp } from 'lucide-react';
import { useState } from 'react';
import { Add } from './Add';
import { problem, useApi, type Resource, type Resources as Data } from './api';
import { Box, date, Dot, Name, Pending, Section, Small } from './ui';
import { useWords } from './words';

export function Resources({ go }: { go: (part: string) => void }) {
    const { t, locale } = useWords();
    const api = useApi();
    const client = useQueryClient();
    const can = { run: useServerPermission('ext.cfxtools.resources'), install: useServerPermission('ext.cfxtools.install'), console: useServerPermission('control.console'), write: useServerPermission('file.update') };
    const [search, setSearch] = useState('');
    const [show, setShow] = useState<'all' | 'ensured' | 'wrong'>('all');
    const [adding, setAdding] = useState(false);
    const [asked, setAsked] = useState<{ what: 'remove' | 'take' | 'give' | 'stop' | 'restart' | 'restore'; one?: Resource; copy?: string; name?: string } | null>(null);
    const query = useQuery({ queryKey: api.key('resources'), queryFn: () => api.get<Data>('/resources'), staleTime: 10_000, retry: 1 });
    const keep = (data: Data) => client.setQueryData(api.key('resources'), data);
    const fail = (error: unknown) => toast.error(problem(t, error));
    const again = () => client.invalidateQueries({ queryKey: api.key('resources') });
    const power = useMutation({
        mutationFn: (sent: { do: string; name?: string }) => api.post('/resources/power', sent),
        onSuccess: (_, sent) => {
            toast.success(t('resources.told', { name: sent.name ?? 'refresh' }));
            setAsked(null);
            // The server needs a moment before it says anything else.
            setTimeout(again, 1500);
        },
        onError: fail,
    });
    const ensure = useMutation({ mutationFn: (sent: { name: string; on: boolean }) => api.put<Data>('/resources/ensure', sent), onSuccess: keep, onError: fail });
    const order = useMutation({ mutationFn: (names: string[]) => api.put<Data>('/resources/order', { names }), onSuccess: keep, onError: fail });
    const act = useMutation({
        mutationFn: async () => {
            if (asked?.what === 'take' || asked?.what === 'give') keep(await api.put<Data>('/resources/manage', { take: asked.what === 'take' }));
            else if (asked?.what === 'remove') {
                const done = await api.post<{ trash: boolean; wait: boolean; starting: boolean }>('/resources/remove', { path: asked.one!.path });
                toast.success(t(done.trash ? 'resources.in_trash' : 'resources.removed', { name: asked.one!.folder }));
                if (done.wait) toast.info(t(done.starting ? 'starting_now' : 'next_start'));
                await again();
            } else if (asked?.what === 'restore') {
                const done = await api.post<{ wait: boolean; starting: boolean }>(`/resources/copies/${asked.copy}`);
                toast.success(t('resources.restored', { name: asked.name! }));
                if (done.wait) toast.info(t(done.starting ? 'starting_now' : 'next_start'));
                await again();
            }
        },
        onSuccess: () => setAsked(null),
    });
    const data = query.data;
    if (!data) return <Pending error={query.error} again={() => void query.refetch()} />;

    const on = data.state === 'running';
    const words = search.trim().toLowerCase();
    const list = data.resources.filter((one) => (show === 'all' || (show === 'ensured' ? one.ensured : one.wrong.length > 0)) && (!words || `${one.folder} ${one.title} ${one.author} ${one.category}`.toLowerCase().includes(words)));
    const busy = ensure.isPending || order.isPending;
    const move = (name: string, step: number) => {
        const names = [...data.starts];
        const at = names.indexOf(name);
        const to = at + step;
        if (at < 0 || to < 0 || to >= names.length) return;
        [names[at], names[to]] = [names[to]!, names[at]!];
        order.mutate(names);
    };
    const ask = (what: NonNullable<typeof asked>['what'], one?: Resource) => {
        act.reset();
        setAsked({ what, one });
    };

    return (
        <div className='cfxtl-stack'>
            {data.txadmin && <p className='cfxtl-note'><Dot tone='warn' />{t('warn.txadmin_files')}</p>}
            {data.missing.length > 0 && <p className='cfxtl-note'><Dot tone='warn' />{t('resources.missing', { names: data.missing.join(', ') })}</p>}
            {can.run && can.write && (data.taken || data.byHand > 0) && (
                <div className='cfxtl-note'>
                    <p>{t(data.taken ? 'resources.ours_list' : 'resources.hand_list')}</p>
                    <Small onClick={() => ask(data.taken ? 'give' : 'take')}>{t(data.taken ? 'resources.give' : 'resources.take')}</Small>
                </div>
            )}
            <Section
                title={t('tabs.resources')}
                actions={
                    <div className='cfxtl-actions'>
                        {can.run && can.console && on && <Small loading={power.isPending && power.variables?.do === 'refresh'} onClick={() => power.mutate({ do: 'refresh' })}>{t('resources.refresh')}</Small>}
                        {can.install && <Small primary onClick={() => setAdding(true)}>{t('resources.add')}</Small>}
                    </div>
                }
            >
                {data.resources.length === 0 ? (
                    <div className='cfxtl-empty'>
                        <p>{t('resources.empty')}</p>
                        <Small onClick={() => go('sets')}>{t('tabs.sets')}</Small>
                    </div>
                ) : (
                    <>
                        <div className='cfxtl-bar'>
                            <Input type='search' value={search} aria-label={t('resources.search')} placeholder={t('resources.search')} onChange={(event) => setSearch(event.target.value)} />
                            <div className='cfxtl-picks' role='group' aria-label={t('resources.show')}>
                                {(['all', 'ensured', 'wrong'] as const).map((one) => (
                                    <button key={one} type='button' aria-pressed={show === one} onClick={() => setShow(one)}>{t(`resources.show_${one}`)}</button>
                                ))}
                            </div>
                        </div>
                        {data.more && <p className='cfxtl-quiet'>{t('resources.more')}</p>}
                        {list.length === 0 && <p className='cfxtl-quiet'>{t('resources.none_found')}</p>}
                        <ul className='cfxtl-rows'>
                            {list.map((one) => {
                                const at = data.starts.indexOf(one.folder);
                                return (
                                    <li key={one.path} className='cfxtl-row cfxtl-res'>
                                        <div className='cfxtl-row-text'>
                                            <p className='cfxtl-head'>
                                                <span className='cfxtl-lead'>
                                                    <Dot tone={one.wrong.length ? 'warn' : one.running ? 'good' : 'off'} />
                                                    <strong><Name>{one.folder}</Name></strong>
                                                </span>
                                                {one.version && <span className='cfxtl-quiet'><bdi>{one.version}</bdi></span>}
                                                <span className='cfxtl-quiet'>
                                                    {one.running === null ? (one.ensured ? t('resources.ensured_at', { place: one.place! }) : t('resources.not_ensured'))
                                                        : t(one.running ? 'resources.running' : 'resources.stopped')}
                                                </span>
                                            </p>
                                            <p className='cfxtl-quiet'>
                                                {one.category && <span><bdi dir='ltr'>{one.category}</bdi></span>}
                                                {one.author && <span>{t('resources.by', { author: one.author })}</span>}
                                                {one.needs.length > 0 && <span>{t('resources.needs', { names: one.needs.join(', ') })}</span>}
                                            </p>
                                            {one.about && <p className='cfxtl-quiet cfxtl-clip'><bdi>{one.about}</bdi></p>}
                                            {one.wrong.map((w, n) => <p key={n} className='cfxtl-wrong'>{t(`warn.${w.key}`, { name: one.folder, other: w.other ?? '' })}</p>)}
                                        </div>
                                        <div className='cfxtl-side'>
                                            {can.run && can.write && (
                                                <span className='cfxtl-switch'>
                                                    <Switch
                                                        checked={one.ensured}
                                                        disabled={busy || (one.ensured && (!one.ours || one.by !== one.folder))}
                                                        onChange={(value: boolean) => ensure.mutate({ name: one.folder, on: value })}
                                                        label={t(one.ensured && !one.ours ? 'resources.by_hand' : one.ensured && one.by !== one.folder ? 'resources.by_category' : 'resources.with_server')}
                                                        controlPosition='end'
                                                    />
                                                </span>
                                            )}
                                            {can.run && can.write && at >= 0 && data.starts.length > 1 && !words && show !== 'wrong' && (
                                                <span className='cfxtl-order'>
                                                    <button type='button' className='cfxtl-icon' disabled={busy || at === 0} aria-label={t('resources.earlier', { name: one.folder })} onClick={() => move(one.folder, -1)}><ChevronUp aria-hidden /></button>
                                                    <button type='button' className='cfxtl-icon' disabled={busy || at === data.starts.length - 1} aria-label={t('resources.later', { name: one.folder })} onClick={() => move(one.folder, 1)}><ChevronDown aria-hidden /></button>
                                                </span>
                                            )}
                                            <span className='cfxtl-actions'>
                                                {can.run && can.console && on && (
                                                    <>
                                                        {one.running !== true && <Small loading={power.isPending && power.variables?.name === one.folder} onClick={() => power.mutate({ do: 'ensure', name: one.folder })}>{t('resources.start')}</Small>}
                                                        {one.running !== false && <Small onClick={() => ask('restart', one)}>{t('resources.restart')}</Small>}
                                                        {one.running !== false && <Small onClick={() => ask('stop', one)}>{t('resources.stop')}</Small>}
                                                    </>
                                                )}
                                                {can.install && <Small onClick={() => ask('remove', one)}>{t('resources.remove')}</Small>}
                                            </span>
                                        </div>
                                    </li>
                                );
                            })}
                        </ul>
                    </>
                )}
                {data.other.length > 0 && <p className='cfxtl-quiet'>{t('resources.other', { names: data.other.slice(0, 12).join(', ') })}</p>}
            </Section>
            {can.install && data.copies.length > 0 && (
                <Section title={t('resources.copies')} about={t('resources.copies_about')}>
                    <ul className='cfxtl-rows'>
                        {data.copies.slice(0, 15).map((copy) => (
                            <li key={copy.id} className='cfxtl-row'>
                                <div className='cfxtl-row-text'>
                                    <strong><Name>{copy.name}</Name></strong>
                                    <span className='cfxtl-quiet'>{copy.at && date(copy.at, locale)}</span>
                                </div>
                                <Small onClick={() => { act.reset(); setAsked({ what: 'restore', copy: copy.id, name: copy.name }); }}>{t('resources.restore')}</Small>
                            </li>
                        ))}
                    </ul>
                </Section>
            )}
            <Add open={adding} onClose={() => setAdding(false)} />
            <Box
                open={asked !== null}
                title={asked ? t(`ask.${asked.what}`, { name: asked.one?.folder ?? asked.name ?? '' }) : ''}
                go={asked ? t(`ask.${asked.what}_go`) : undefined}
                danger={asked?.what === 'remove' || asked?.what === 'stop'}
                pending={act.isPending || power.isPending}
                error={act.error}
                onClose={() => setAsked(null)}
                onGo={() => (asked?.what === 'stop' || asked?.what === 'restart' ? power.mutate({ do: asked.what, name: asked.one!.folder }) : act.mutate())}
            >
                {asked && <p>{t(asked.what === 'remove' ? (data.trash ? 'ask.remove_trash' : 'ask.remove_about') : `ask.${asked.what}_about`)}</p>}
                {asked?.what === 'stop' && data.resources.some((one) => one.needs.includes(asked.one!.folder)) && (
                    <p className='cfxtl-wrong'>{t('ask.stop_needed', { names: data.resources.filter((one) => one.needs.includes(asked.one!.folder)).map((one) => one.folder).join(', ') })}</p>
                )}
            </Box>
        </div>
    );
}
