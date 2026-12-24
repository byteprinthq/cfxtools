import { toast, Spinner } from '@pterodactyl/sdk';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { useEffect, useRef } from 'react';
import { useApi, type Job } from './api';
import { Small } from './ui';
import { useWords } from './words';

/** The one job of this server, asked every second while it runs, not at all otherwise. */
export function useJob() {
    const api = useApi();
    return useQuery({
        queryKey: api.key('job'),
        queryFn: async () => (await api.get<{ job: Job | null }>('/job')).job,
        refetchInterval: (query) => (query.state.data?.status === 'running' ? 1200 : false),
    });
}

/** Above every part: what is going on, and how it ended, until it is put away. */
export function JobLine() {
    const { t } = useWords();
    const api = useApi();
    const client = useQueryClient();
    const { data: job } = useJob();
    const was = useRef(job?.status);
    useEffect(() => {
        if (was.current === 'running' && job && job.status !== 'running') void client.invalidateQueries({ queryKey: ['cfxtools', api.uuid], predicate: (query) => query.queryKey[2] !== 'job' });
        was.current = job?.status;
    }, [job?.status]);
    // Without the right to see files the details are left out, and then there is nothing to say about a finished one.
    if (!job || job.status === 'ask' || (job.status === 'done' && job.build === undefined && job.added === undefined)) return null;
    const what = job.kind === 'set' ? t(`sets.${job.with?.set}.name`) : job.kind === 'version' ? t('tabs.versions') : t('resources.add');
    const done = job.kind === 'version' ? t('job.version_done', { build: job.build ?? 0 })
        : job.kind === 'set' ? t('job.set_done', { added: job.added?.join(', ') || t('job.nothing'), kept: job.kept?.join(', ') || t('job.nothing') }) : '';
    return (
        <div className='cfxtl-job' role='status' data-status={job.status}>
            {job.status === 'running' && <Spinner />}
            <p>
                <strong>{what}</strong>{' '}
                {job.status === 'running' ? t(`job.${job.kind}`) : job.status === 'failed' ? (job.error ? t(`errors.${job.error}`, job.values) : '') : done}
                {job.wait && <> {t(job.starting ? 'starting_now' : 'next_start')}</>}
            </p>
            {job.status !== 'running' && (
                <Small onClick={() => api.remove('/job').then(() => client.invalidateQueries({ queryKey: api.key('job') }), () => toast.error(t('errors.node')))}>{t('ok')}</Small>
            )}
        </div>
    );
}
