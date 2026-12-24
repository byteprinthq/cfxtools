import { http, Input, Select, toast } from '@pterodactyl/sdk';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useEffect, useState } from 'react';
import { useApi, type Resources } from './api';
import { useJob } from './Job';
import { Box, Check, Field, Name, size } from './ui';
import { useWords } from './words';

/** Two steps: fetch and look, then decide what goes where. Nothing on the server changes before the second. */
export function Add({ open, onClose }: { open: boolean; onClose: () => void }) {
    const { t, locale } = useWords();
    const api = useApi();
    const client = useQueryClient();
    const { data: job } = useJob();
    const resources = useQuery({ queryKey: api.key('resources'), queryFn: () => api.get<Resources>('/resources'), enabled: open, staleTime: 10_000 });
    const [url, setUrl] = useState('');
    const [file, setFile] = useState<File | null>(null);
    const [category, setCategory] = useState('[added]');
    const [skip, setSkip] = useState<string[]>([]);
    const [replace, setReplace] = useState(false);
    const [ensure, setEnsure] = useState(true);
    const look = job?.kind === 'look' ? job : null;
    const found = look?.status === 'ask' ? (look.found ?? []) : null;
    const take = (found ?? []).filter((one) => !skip.includes(one.key));
    useEffect(() => { setSkip([]); setReplace(false); }, [look?.id]);
    const fetch = useMutation({
        mutationFn: async () => {
            if (!file) return api.post('/resources/look', { url: url.trim() });
            const room = await api.post<{ folder: string; most: number }>('/resources/room');
            if (file.size > room.most) throw { response: { data: { error: 'too_big', values: { size: Math.floor(room.most / 1_048_576) } } } };
            // The panel signs an address of the node; the file goes there directly.
            const { data } = await http.get<{ attributes: { url: string } }>(`/api/client/servers/${api.uuid}/files/upload`);
            const form = new FormData();
            const name = file.name.replace(/[^\w.\- ]/g, '_').replace(/^\.+/, '').slice(-100);
            form.append('files', file, name);
            await http.post(data.attributes.url, form, { params: { directory: room.folder }, headers: { 'Content-Type': 'multipart/form-data' }, timeout: 0 });
            return api.post('/resources/look', { file: name });
        },
        onSuccess: () => client.invalidateQueries({ queryKey: api.key('job') }),
    });
    const place = useMutation({
        mutationFn: () => api.post<{ added: string[]; updated: string[]; wait: boolean; starting: boolean }>('/resources/place', {
            id: look!.id, replace, ensure,
            take: take.map((one) => ({ key: one.key, category: [category.trim(), one.category].filter(Boolean).join('/') })),
        }),
        onSuccess: async (done) => {
            toast.success(t('add.done', { names: [...done.added, ...done.updated].join(', ') }));
            if (done.wait) toast.info(t(done.starting ? 'starting_now' : 'next_start'));
            setUrl('');
            setFile(null);
            onClose();
            await client.invalidateQueries({ queryKey: ['cfxtools', api.uuid] });
        },
    });
    const running = look?.status === 'running' || fetch.isPending;
    const exists = take.filter((one) => one.exists);
    const close = () => {
        if (found) void api.remove('/job').then(() => client.invalidateQueries({ queryKey: api.key('job') }));
        fetch.reset();
        place.reset();
        onClose();
    };
    const categories = [...new Set(['[added]', ...(resources.data?.categories.filter((one) => !one.includes('/')) ?? [])])];
    return (
        <Box
            open={open}
            title={t('resources.add')}
            go={t(found ? 'add.put' : 'add.look')}
            pending={running || place.isPending}
            disabled={found ? take.length === 0 || (exists.length > 0 && !replace) : !file && !url.trim().startsWith('https://')}
            error={fetch.error ?? place.error ?? (look?.status === 'failed' ? { response: { data: { error: look.error, values: look.values } } } : null)}
            onClose={close}
            onGo={() => (found ? place.mutate() : fetch.mutate())}
        >
            {!found ? (
                <>
                    <Field label={t('add.address')} help={t('add.address_help')}>
                        {(id) => <Input id={id} dir='ltr' value={url} disabled={running || !!file} placeholder='https://github.com/owner/resource' onChange={(event) => setUrl(event.target.value)} />}
                    </Field>
                    <Field label={t('add.file')} help={t('add.file_help')}>
                        {(id) => (
                            <label className={`cfxtl-file${file ? ' cfxtl-file-set' : ''}`}>
                                <input id={id} type='file' accept='.zip' disabled={running} onChange={(event) => setFile(event.target.files?.[0] ?? null)} />
                                <bdi>{file ? file.name : t('add.file_choose')}</bdi>
                            </label>
                        )}
                    </Field>
                    <p className='cfxtl-quiet'>{t(running ? 'job.look' : 'add.trust')}</p>
                </>
            ) : (
                <>
                    <p>{t('add.found')}</p>
                    {!!look?.left?.length && <p className='cfxtl-wrong'>{t('add.left', { names: look.left.join(', ') })}</p>}
                    <ul className='cfxtl-rows cfxtl-found'>
                        {found.map((one) => (
                            <li key={one.key} className='cfxtl-row'>
                                <Check
                                    checked={!skip.includes(one.key)}
                                    onChange={(on) => setSkip(on ? skip.filter((key) => key !== one.key) : [...skip, one.key])}
                                    label={
                                        <span className='cfxtl-row-text'>
                                            <strong><Name>{one.name}</Name> {one.version && <span className='cfxtl-quiet'><bdi>{one.version}</bdi></span>}</strong>
                                            <span className='cfxtl-quiet'>{size(one.bytes, locale)}{one.author && <span> {t('resources.by', { author: one.author })}</span>}</span>
                                            {one.needs.length > 0 && <span className='cfxtl-quiet'>{t('resources.needs', { names: one.needs.join(', ') })}</span>}
                                            {one.exists && <span className='cfxtl-wrong'>{t('add.exists', { path: one.exists })}</span>}
                                        </span>
                                    }
                                />
                            </li>
                        ))}
                    </ul>
                    <Field label={t('add.category')} help={t('add.category_help')}>
                        {(id) => <Select id={id} value={category} onChange={(value) => setCategory(String(value))} options={categories.map((one) => ({ value: one, label: one }))} />}
                    </Field>
                    {exists.length > 0 && <Check checked={replace} onChange={setReplace} label={t('add.replace')} />}
                    <Check checked={ensure} onChange={setEnsure} label={t('add.ensure')} />
                </>
            )}
        </Box>
    );
}
