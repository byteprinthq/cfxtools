import { PageHeading, ServerContentBlock, Spinner, useServerPermission } from '@pterodactyl/sdk';
import { useEffect, useState } from 'react';
import { JobLine } from './Job';
import { Overview } from './Overview';
import { People } from './People';
import { Permissions } from './Permissions';
import { Resources } from './Resources';
import { Sets } from './Sets';
import { Versions } from './Versions';
import { useWords } from './words';

const asked = () => new URLSearchParams(location.hash.slice(1)).get('part') ?? '';

export default function Page() {
    const { t, silent, dir } = useWords();
    const files = useServerPermission('file.read');
    const reads = useServerPermission('file.read-content');
    const permissions = useServerPermission('ext.cfxtools.permissions');
    const people = useServerPermission('ext.cfxtools.people');
    const both = files && reads;
    const open = both ? ['overview', 'resources', permissions && 'permissions', people && 'people', 'versions', 'sets'].filter((one) => typeof one === 'string') : [];
    const [chosen, setChosen] = useState(asked);
    const part = open.includes(chosen) ? chosen : 'overview';
    useEffect(() => {
        document.getElementById(`cfxtl-tab-${part}`)?.scrollIntoView({ block: 'nearest', inline: 'nearest' });
    }, [part, silent]);
    if (silent) return <div className='cfxtl-waiting'><Spinner /></div>;
    const go = (to: string) => {
        setChosen(to);
        history.replaceState(history.state, '', `#part=${to}`);
    };
    return (
        <ServerContentBlock title={t('title')}>
            <div className='cfxtl-page' dir={dir}>
                <PageHeading title={t('title')} description={t('about')} />
                {!both ? (
                    <p className='cfxtl-note'>{t('errors.files')}</p>
                ) : (
                    <>
                        <div role='tablist' aria-label={t('title')} className='cfxtl-tabs'>
                            {open.map((one, n) => (
                                <button
                                    key={one}
                                    type='button'
                                    role='tab'
                                    id={`cfxtl-tab-${one}`}
                                    aria-selected={part === one}
                                    aria-controls='cfxtl-part'
                                    tabIndex={part === one ? 0 : -1}
                                    className='cfxtl-tab'
                                    onClick={() => go(one)}
                                    onKeyDown={(event) => {
                                        const right = dir === 'rtl' ? -1 : 1;
                                        const step = event.key === 'ArrowRight' ? right : event.key === 'ArrowLeft' ? -right : 0;
                                        if (!step) return;
                                        const next = open[(n + step + open.length) % open.length]!;
                                        go(next);
                                        document.getElementById(`cfxtl-tab-${next}`)?.focus();
                                    }}
                                >
                                    {t(`tabs.${one}`)}
                                </button>
                            ))}
                        </div>
                        <JobLine />
                        <div role='tabpanel' id='cfxtl-part' aria-labelledby={`cfxtl-tab-${part}`} key={part} className='cfxtl-part'>
                            {part === 'overview' && <Overview go={go} parts={open} />}
                            {part === 'resources' && <Resources go={go} />}
                            {part === 'permissions' && <Permissions />}
                            {part === 'people' && <People go={go} />}
                            {part === 'versions' && <Versions />}
                            {part === 'sets' && <Sets />}
                        </div>
                    </>
                )}
                <p className='cfxtl-quiet cfxtl-legal'>{t('legal')}</p>
            </div>
        </ServerContentBlock>
    );
}
