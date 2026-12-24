import { Input, Select, toast, useServerPermission } from '@pterodactyl/sdk';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';
import { useApi, type People as Data, type Player } from './api';
import { Box, date, Dot, Field, Name, Pending, Section, Small, Wrong } from './ui';
import { otherNumber } from './ids';
import { useWords } from './words';

type Act = 'kick' | 'ban' | 'message' | 'unban';
const times = [60, 1440, 4320, 10080, 43200, 0];

export function People({ go }: { go: (part: string) => void }) {
    const { t, locale } = useWords();
    const api = useApi();
    const client = useQueryClient();
    const console = useServerPermission('control.console');
    const update = useServerPermission('file.update');
    const [asked, setAsked] = useState<{ act: Act; player?: Player; ban?: string; name: string } | null>(null);
    const [text, setText] = useState('');
    const [minutes, setMinutes] = useState(1440);
    const query = useQuery({ queryKey: api.key('people'), queryFn: () => api.get<Data>('/people'), staleTime: 10_000, retry: 1 });
    const names = useMutation({ mutationFn: () => api.post<Data>('/people/names'), onSuccess: (data) => client.setQueryData(api.key('people'), data) });
    const act = useMutation({
        mutationFn: () => api.post('/people', { do: asked!.act, id: asked!.player?.id ?? null, ban: asked!.ban ?? null, name: asked!.name, text, minutes: asked!.act === 'ban' ? minutes : null }),
        onSuccess: async () => {
            toast.success(t(`people.done_${asked!.act}`, { name: asked!.name }));
            setAsked(null);
            await client.invalidateQueries({ queryKey: api.key('people') });
        },
    });
    const data = query.data;
    if (!data) return <Pending error={query.error} again={() => void query.refetch()} />;
    const open = (act_: Act, player?: Player, extra?: { ban: string; name: string }) => {
        act.reset();
        setText('');
        setAsked({ act: act_, player, name: extra?.name ?? player?.name ?? '', ban: extra?.ban });
    };
    const on = data.state === 'running';
    return (
        <div className='cfxtl-stack'>
            {on && data.how !== 'web' && console && update && (
                <div className='cfxtl-note'>
                    <p>{t(data.token ? 'people.token_waits' : 'people.token_missing')}</p>
                    {!data.token && <Small loading={names.isPending} onClick={() => names.mutate()}>{t('people.token')}</Small>}
                    <Wrong error={names.error} />
                </div>
            )}
            {!data.ours && (
                <div className='cfxtl-note'>
                    <p>{t('people.needs_ours')}</p>
                    <Small onClick={() => go('sets')}>{t('tabs.sets')}</Small>
                </div>
            )}
            <Section
                title={t('people.online')}
                actions={
                    <div className='cfxtl-actions'>
                        <Small loading={query.isFetching} onClick={() => void query.refetch()}>{t('again')}</Small>
                        {console && on && <Small onClick={() => open('message')}>{t('people.everyone')}</Small>}
                    </div>
                }
            >
                {data.players.length === 0 ? (
                    <p className='cfxtl-quiet'>
                        {data.how === 'off' ? t('people.off') : data.how === 'none' ? t('people.no_answer') : data.how === 'hidden' && data.count ? t('people.hidden', { count: data.count }) : t('people.nobody')}
                    </p>
                ) : (
                    <ul className='cfxtl-rows'>
                        {data.players.map((one) => (
                            <li key={one.id} className='cfxtl-row'>
                                <div className='cfxtl-row-text'>
                                    <p className='cfxtl-head'>
                                        <strong><Name>{one.name}</Name></strong>
                                        <span className='cfxtl-quiet'>{t('people.id', { id: one.id })}</span>
                                        {one.ping >= 0 && <span className='cfxtl-quiet'><Dot tone={one.ping < 100 ? 'good' : one.ping < 200 ? 'warn' : 'bad'} />{t('people.ping', { ms: one.ping })}</span>}
                                    </p>
                                    {one.identifiers.map((id) => <code key={id} className='cfxtl-code' dir='auto'>{otherNumber(id) === null ? id : t('rights.other_account', { number: otherNumber(id)! })}</code>)}
                                </div>
                                {console && (
                                    <span className='cfxtl-actions'>
                                        {data.ours && <Small onClick={() => open('message', one)}>{t('people.message')}</Small>}
                                        <Small onClick={() => open('kick', one)}>{t('people.kick')}</Small>
                                        {data.ours && <Small onClick={() => open('ban', one)}>{t('people.ban')}</Small>}
                                    </span>
                                )}
                            </li>
                        ))}
                    </ul>
                )}
            </Section>
            <Section title={t('people.bans')} about={t(data.txadmin ? 'people.bans_txadmin' : 'people.bans_about')}>
                {data.broken && <p className='cfxtl-wrong'>{t('people.broken')}</p>}
                {data.bans.length === 0 ? (
                    <p className='cfxtl-quiet'>{t('people.no_bans')}</p>
                ) : (
                    <ul className='cfxtl-rows'>
                        {data.bans.map((ban) => (
                            <li key={ban.id} className='cfxtl-row'>
                                <div className='cfxtl-row-text'>
                                    <strong><Name>{ban.name}</Name></strong>
                                    <span className='cfxtl-quiet'>{ban.until ? t('people.until', { date: date(ban.until * 1000, locale) }) : t('people.forever')}</span>
                                    {ban.reason && <span><bdi>{ban.reason}</bdi></span>}
                                </div>
                                {console && update && <Small onClick={() => open('unban', undefined, { ban: ban.id, name: ban.name })}>{t('people.lift')}</Small>}
                            </li>
                        ))}
                    </ul>
                )}
            </Section>
            <Box
                open={asked !== null}
                title={asked ? t(asked.act === 'message' && !asked.player ? 'people.everyone' : `people.ask_${asked.act}`, { name: asked.name }) : ''}
                go={asked ? t(asked.act === 'unban' ? 'people.lift' : asked.act === 'message' ? 'people.send' : `people.${asked.act}`) : undefined}
                danger={asked?.act === 'ban' || asked?.act === 'kick'}
                disabled={asked?.act === 'message' && !text.trim()}
                pending={act.isPending}
                error={act.error}
                onClose={() => setAsked(null)}
                onGo={() => act.mutate()}
            >
                {asked && asked.act !== 'unban' && (
                    <Field label={t(asked.act === 'message' ? 'people.message' : 'people.reason')} help={asked.act === 'message' ? undefined : t('people.reason_help')}>
                        {(id) => <Input id={id} dir='auto' maxLength={120} value={text} onChange={(event) => setText(event.target.value)} />}
                    </Field>
                )}
                {asked?.act === 'ban' && (
                    <Field label={t('people.time')}>
                        {(id) => <Select id={id} value={String(minutes)} onChange={(value) => setMinutes(Number(value))} options={times.map((one) => ({ value: String(one), label: t(`people.time_${one}`) }))} />}
                    </Field>
                )}
                {asked?.act === 'unban' && <p>{t('people.lift_about')}</p>}
            </Box>
        </div>
    );
}
