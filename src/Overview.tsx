import { useQuery } from '@tanstack/react-query';
import { useApi, type Overview as Data, type Tone } from './api';
import { Dot, Pending, Section, Small } from './ui';
import { useWords } from './words';

const PART: Record<string, string> = {
    failed: 'resources', ensure_missing: 'resources', needs_missing: 'resources', needs_onesync: 'resources', needs_build: 'versions',
    double: 'resources', old_build: 'versions', build_ended: 'versions',
};

export function Overview({ go, parts }: { go: (part: string) => void; parts: string[] }) {
    const { t, locale } = useWords();
    const api = useApi();
    const { data, error, refetch } = useQuery({ queryKey: api.key('overview'), queryFn: () => api.get<Data>('/overview'), staleTime: 10_000, retry: 1 });
    if (!data) return <Pending error={error} again={() => void refetch()} />;
    const n = (value: number) => new Intl.NumberFormat(locale).format(value);
    const state: Tone = data.state === 'running' ? 'good' : data.state === 'offline' ? 'off' : 'busy';
    const facts: [string, React.ReactNode, React.ReactNode][] = [
        [t('overview.players'), data.players === null ? t('overview.unknown') : n(data.players), data.slots ? t('overview.slots', { count: n(data.slots) }) : t('overview.no_slots')],
        [t('overview.build'), data.build === null ? t('overview.unknown') : <bdi>{data.build}</bdi>,
            data.recommended === null ? t('overview.no_list') : data.build !== null && data.build >= data.recommended ? t('overview.current') : t('overview.recommended', { build: data.recommended })],
        [t('overview.key'), data.key ? t('overview.key_set') : t('overview.key_missing'), t('overview.key_hidden')],
        [t('overview.resources'), n(data.resources), t('overview.ensured', { count: n(data.ensured) })],
    ];
    return (
        <div className='cfxtl-stack'>
            <div className='cfxtl-status'>
                <p>
                    <Dot tone={state} />
                    {t(`state.${['running', 'offline', 'starting', 'stopping'].includes(data.state) ? data.state : 'offline'}`)}
                    <span className='cfxtl-quiet'>{data.redm ? 'RedM' : 'FiveM'}</span>
                    <span className='cfxtl-quiet'>{t(`overview.onesync_${data.onesync}`)}</span>
                </p>
                <Small onClick={() => void refetch()}>{t('again')}</Small>
            </div>
            <dl className='cfxtl-facts'>
                {facts.map(([name, value, about]) => (
                    <div key={name}>
                        <dt>{name}</dt>
                        <dd>{value}</dd>
                        <dd className='cfxtl-quiet'>{about}</dd>
                    </div>
                ))}
            </dl>
            <Section title={t('overview.check')} about={data.warnings.length ? undefined : t('overview.fine')}>
                <ul className='cfxtl-rows'>
                    {data.warnings.map((one, at) => (
                        <li key={at} className='cfxtl-row'>
                            <div className='cfxtl-row-text'>
                                <p>
                                    <Dot tone={one.kind === 'note' ? 'off' : one.kind} />
                                    {t(`warn.${one.key}`, one.values)}
                                </p>
                                {one.line && <code className='cfxtl-code' dir='ltr'>{one.line}</code>}
                            </div>
                            {PART[one.key] && parts.includes(PART[one.key]!) && <Small onClick={() => go(PART[one.key]!)}>{t(`tabs.${PART[one.key]}`)}</Small>}
                        </li>
                    ))}
                </ul>
            </Section>
        </div>
    );
}
