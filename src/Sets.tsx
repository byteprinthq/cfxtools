import { useServerPermission } from '@pterodactyl/sdk';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';
import { useApi, type SetInfo } from './api';
import { useJob } from './Job';
import { Box, Dot, Pending, Small } from './ui';
import { useWords } from './words';

export function Sets() {
    const { t } = useWords();
    const api = useApi();
    const client = useQueryClient();
    const may = useServerPermission('ext.cfxtools.install');
    const { data: job } = useJob();
    const query = useQuery({ queryKey: api.key('sets'), queryFn: () => api.get<{ sets: SetInfo[]; address: boolean }>('/sets'), staleTime: 30_000, retry: 1 });
    const [asked, setAsked] = useState<SetInfo | null>(null);
    const start = useMutation({
        mutationFn: () => api.post('/sets', { set: asked!.id }),
        onSuccess: async () => {
            setAsked(null);
            await client.invalidateQueries({ queryKey: api.key('job') });
        },
    });
    const data = query.data;
    if (!data) return <Pending error={query.error} again={() => void query.refetch()} />;
    return (
        <div className='cfxtl-stack'>
            <p className='cfxtl-quiet'>{t('sets.about')}</p>
            <ul className='cfxtl-sets'>
                {data.sets.map((set) => (
                    <li key={set.id}>
                        <h3>{t(`sets.${set.id}.name`)}</h3>
                        <p>{t(`sets.${set.id}.about`)}</p>
                        <p className='cfxtl-quiet'>
                            {set.fetches ? t(set.licence ? 'sets.licence' : 'sets.no_licence', { licence: set.licence ?? '' }) : t('sets.ours')}{' '}
                            {set.home && <a className='cfxtl-link' href={set.home} target='_blank' rel='noreferrer noopener'>{t('sets.source')}</a>}
                        </p>
                        {set.needs.map((need) => <p key={need} className='cfxtl-quiet'><Dot tone='warn' />{t(`sets.needs_${need}`)}</p>)}
                        <div className='cfxtl-set-foot'>
                            {set.there ? <span className='cfxtl-quiet'><Dot tone='good' />{t('sets.there')}</span>
                                : !set.fetches || data.address ? may && <Small disabled={job?.status === 'running'} onClick={() => { start.reset(); setAsked(set); }}>{t('sets.use')}</Small>
                                : <span className='cfxtl-quiet'>{t('errors.plan')}</span>}
                        </div>
                    </li>
                ))}
            </ul>
            <Box open={asked !== null} title={asked ? t(`sets.${asked.id}.name`) : ''} go={t('sets.use')} pending={start.isPending} error={start.error} onClose={() => setAsked(null)} onGo={() => start.mutate()}>
                {asked && (
                    <>
                        <p>{t(asked.fetches ? 'sets.ask_fetch' : 'sets.ask_ours')}</p>
                        {asked.ensure.length > 0 && <code className='cfxtl-code cfxtl-block' dir='ltr'>{asked.ensure.map((name) => `ensure ${name}`).join('\n')}</code>}
                    </>
                )}
            </Box>
        </div>
    );
}
