import { useServerPermission } from '@pterodactyl/sdk';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';
import { useApi, type Versions as Data } from './api';
import { useJob } from './Job';
import { Box, date, Dot, Pending, Section, Small } from './ui';
import { useWords } from './words';

export function Versions() {
    const { t, locale } = useWords();
    const api = useApi();
    const client = useQueryClient();
    const may = useServerPermission('ext.cfxtools.versions');
    const { data: job } = useJob();
    const query = useQuery({ queryKey: api.key('versions'), queryFn: () => api.get<Data>('/versions'), staleTime: 30_000, retry: 1 });
    const [asked, setAsked] = useState<{ channel: string; build: number | null } | null>(null);
    const change = useMutation({
        mutationFn: () => api.post('/versions', { channel: asked!.channel }),
        onSuccess: async () => {
            setAsked(null);
            await client.invalidateQueries({ queryKey: api.key('job') });
        },
    });
    const data = query.data;
    if (!data) return <Pending error={query.error} again={() => void query.refetch()} />;
    const off = data.state === 'offline';
    const can = may && data.allowed && data.here;
    const ends = (value: string | null) => (value && new Date(value).getFullYear() < 2100 ? t('versions.ends', { date: date(value, locale) }) : '');
    const rows: { channel: string; build: number | null; about: string }[] = [
        ...Object.entries(data.channels ?? {}).map(([channel, one]) => ({ channel, build: one.build, about: ends(one.ends) })),
        ...(data.previous ? [{ channel: 'previous', build: data.previous.build, about: '' }] : []),
    ];
    return (
        <div className='cfxtl-stack'>
            {!data.here && <p className='cfxtl-note'><Dot tone='warn' />{t('errors.no_alpine')}</p>}
            {may && !data.allowed && <p className='cfxtl-note'>{t('errors.plan')}</p>}
            {can && !off && <p className='cfxtl-note'><Dot tone='busy' />{t('errors.running')}</p>}
            <Section title={data.build === null ? t('versions.unknown') : t('versions.here', { build: data.build })} about={ends(data.ends) || t('versions.about')}>
                {!data.channels && <p className='cfxtl-wrong'>{t('versions.no_list')}</p>}
                <ul className='cfxtl-rows'>
                    {rows.map((row) => (
                        <li key={row.channel} className='cfxtl-row'>
                            <div className='cfxtl-row-text'>
                                <p><strong>{t(`versions.${row.channel}`)}</strong> <bdi>{row.build ?? t('overview.unknown')}</bdi></p>
                                <p className='cfxtl-quiet'>{t(`versions.${row.channel}_about`)} {row.about}</p>
                            </div>
                            {row.build !== null && row.build === data.build ? (
                                <span className='cfxtl-quiet'><Dot tone='good' />{t('versions.installed')}</span>
                            ) : (
                                can && <Small disabled={!off || job?.status === 'running'} onClick={() => { change.reset(); setAsked(row); }}>{t(row.channel === 'previous' ? 'versions.back' : 'versions.use')}</Small>
                            )}
                        </li>
                    ))}
                </ul>
                <p className='cfxtl-quiet'>{t('versions.how')}{data.variable !== null && ` ${t('versions.reinstall', { value: data.variable })}`}</p>
            </Section>
            <Box open={asked !== null} title={t('versions.ask', { build: asked?.build ?? '' })} go={t('versions.use')} pending={change.isPending} error={change.error} onClose={() => setAsked(null)} onGo={() => change.mutate()}>
                <p>{t('versions.ask_about')}</p>
            </Box>
        </div>
    );
}
