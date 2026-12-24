import { Input, Select, useServerPermission } from '@pterodactyl/sdk';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';
import { useApi, type People, type Permissions as Data } from './api';
import { chosen, kinds, otherNumber } from './ids';
import { Box, Field, Name, Pending, Section, Small } from './ui';
import { useWords } from './words';

const abilities = ['kick', 'ban', 'message', 'resources', 'everything', 'own'];
type Sent = { do: 'allow' | 'disallow' | 'join' | 'leave'; who: string; can?: string; object?: string; group?: string; name?: string };

export function Permissions() {
    const { t } = useWords();
    const api = useApi();
    const client = useQueryClient();
    const edit = useServerPermission('file.update');
    const people = useServerPermission('ext.cfxtools.people');
    const query = useQuery({ queryKey: api.key('permissions'), queryFn: () => api.get<Data>('/permissions'), staleTime: 10_000, retry: 1 });
    const online = useQuery({ queryKey: api.key('people'), queryFn: () => api.get<People>('/people'), enabled: people, staleTime: 30_000, retry: false });
    const [form, setForm] = useState<'member' | 'rule' | null>(null);
    const [gone, setGone] = useState<{ sent: Sent; text: string } | null>(null);
    const [kind, setKind] = useState('license');
    const [value, setValue] = useState('');
    const [name, setName] = useState('');
    const [group, setGroup] = useState('moderator');
    const [who, setWho] = useState('group.moderator');
    const [can, setCan] = useState('kick');
    const [object, setObject] = useState('');
    const send = useMutation({
        mutationFn: (sent: Sent) => api.post<Data>('/permissions', sent),
        onSuccess: (data) => {
            client.setQueryData(api.key('permissions'), data);
            setForm(null);
            setGone(null);
        },
    });
    const data = query.data;
    if (!data) return <Pending error={query.error} again={() => void query.refetch()} />;

    const label = (id: string) => {
        if (id.startsWith('group.')) return t('rights.group', { name: id.slice(6) });
        const number = otherNumber(id);
        return data.members.find((one) => one.who === id && one.name)?.name ?? (number === null ? id : t('rights.other_account', { number }));
    };
    // The line in server.cfg stays as it is; only the page does not spell out a kind we do not offer.
    const line = (who: string) => (otherNumber(who) === null ? who : t('rights.other_account', { number: otherNumber(who)! }));
    const sentence = (rule: Data['rules'][number]) => {
        const values = { who: label(rule.who), object: rule.object };
        return t(rule.allow ? (rule.can ? `rights.may_${rule.can}` : 'rights.may_own') : 'rights.may_not', values);
    };
    const open = (which: 'member' | 'rule') => {
        send.reset();
        setValue('');
        setName('');
        setObject('');
        setForm(which);
    };
    const groups = [...new Set(['group.admin', 'group.moderator', ...data.members.map((one) => one.group)])];
    const whos = [...new Set([...groups, ...data.members.map((one) => one.who)])];
    const clean = group.trim().toLowerCase().replace(/[^a-z0-9_-]/g, '');
    const player = online.data?.players.filter((one) => chosen(one.identifiers)) ?? [];

    return (
        <div className='cfxtl-stack'>
            <p className='cfxtl-quiet'>{t('rights.about')}</p>
            <Section title={t('rights.people')} about={t('rights.people_about')} actions={edit ? <Small primary onClick={() => open('member')}>{t('rights.add_person')}</Small> : undefined}>
                {data.members.length === 0 && <p className='cfxtl-quiet'>{t('rights.no_people')}</p>}
                <ul className='cfxtl-rows'>
                    {data.members.map((one) => (
                        <li key={one.who + one.group} className='cfxtl-row'>
                            <div className='cfxtl-row-text'>
                                <p><strong><Name>{one.name || label(one.who)}</Name></strong> <span className='cfxtl-quiet'>{t('rights.group', { name: one.group.replace('group.', '') })}</span></p>
                                <code className='cfxtl-code' dir='auto'>{line(one.who)}</code>
                            </div>
                            {!one.ours ? <span className='cfxtl-quiet'>{t('rights.by_hand')}</span>
                                : edit && <Small onClick={() => { send.reset(); setGone({ sent: { do: 'leave', who: one.who, group: one.group }, text: t('rights.leave', { name: one.name || line(one.who), group: one.group.replace('group.', '') }) }); }}>{t('resources.remove')}</Small>}
                        </li>
                    ))}
                </ul>
            </Section>
            <Section title={t('rights.rules')} about={t(data.ours ? 'rights.rules_about' : 'rights.rules_needs_ours')} actions={edit ? <Small onClick={() => open('rule')}>{t('rights.add_rule')}</Small> : undefined}>
                {data.rules.length === 0 && <p className='cfxtl-quiet'>{t('rights.no_rules')}</p>}
                <ul className='cfxtl-rows'>
                    {data.rules.map((rule) => (
                        <li key={rule.who + rule.object + rule.ours} className='cfxtl-row'>
                            <div className='cfxtl-row-text'>
                                <p>{sentence(rule)}</p>
                                <code className='cfxtl-code' dir='auto'>{line(rule.who)} {rule.can ? '' : rule.object}</code>
                            </div>
                            {!rule.ours ? <span className='cfxtl-quiet'>{t('rights.by_hand')}</span>
                                : edit && <Small onClick={() => { send.reset(); setGone({ sent: { do: 'disallow', who: rule.who, can: rule.can || 'own', object: rule.object }, text: sentence(rule) }); }}>{t('resources.remove')}</Small>}
                        </li>
                    ))}
                </ul>
            </Section>
            <Box
                open={form === 'member'}
                title={t('rights.add_person')}
                go={t('rights.add')}
                disabled={!value.trim() || !clean}
                pending={send.isPending}
                error={send.error}
                onClose={() => setForm(null)}
                onGo={() => send.mutate({ do: 'join', who: `identifier.${kind}:${value.trim().replace(/^.*:/, '')}`, group: `group.${clean}`, name })}
            >
                {player.length > 0 && (
                    <Field label={t('rights.online')}>
                        {(id) => (
                            <Select
                                id={id}
                                value=''
                                onChange={(picked) => {
                                    const one = player.find((p) => String(p.id) === String(picked));
                                    const [k, v] = (one && chosen(one.identifiers)) || ['', ''];
                                    if (one && v) { setKind(k); setValue(v); setName(one.name); }
                                }}
                                options={[{ value: '', label: t('rights.choose') }, ...player.map((one) => ({ value: String(one.id), label: one.name }))]}
                            />
                        )}
                    </Field>
                )}
                <Field label={t('rights.name')}>{(id) => <Input id={id} dir='auto' maxLength={40} value={name} onChange={(event) => setName(event.target.value)} />}</Field>
                <Field label={t('rights.kind')} help={t(`rights.kind_${kind}`)}>
                    {(id) => <Select id={id} value={kind} onChange={(next) => setKind(String(next))} options={kinds.map((one) => ({ value: one, label: one }))} />}
                </Field>
                <Field label={t('rights.identifier')} help={t('rights.identifier_help')}>{(id) => <Input id={id} dir='ltr' value={value} onChange={(event) => setValue(event.target.value)} />}</Field>
                <Field label={t('rights.group_name')} help={t('rights.group_help')}>{(id) => <Input id={id} dir='ltr' maxLength={32} value={group} onChange={(event) => setGroup(event.target.value)} />}</Field>
            </Box>
            <Box
                open={form === 'rule'}
                title={t('rights.add_rule')}
                go={t('rights.add')}
                disabled={can === 'own' && !object.trim()}
                pending={send.isPending}
                error={send.error}
                onClose={() => setForm(null)}
                onGo={() => send.mutate({ do: 'allow', who, can, object: object.trim() || undefined })}
            >
                <Field label={t('rights.who')}>{(id) => <Select id={id} value={who} onChange={(next) => setWho(String(next))} options={whos.map((one) => ({ value: one, label: label(one) }))} />}</Field>
                <Field label={t('rights.can')}>{(id) => <Select id={id} value={can} onChange={(next) => setCan(String(next))} options={abilities.map((one) => ({ value: one, label: t(`rights.can_${one}`) }))} />}</Field>
                {can === 'own' && <Field label={t('rights.object')} help={t('rights.object_help')}>{(id) => <Input id={id} dir='ltr' value={object} placeholder='command.example' onChange={(event) => setObject(event.target.value)} />}</Field>}
                {can === 'everything' && <p className='cfxtl-wrong'>{t('rights.everything_warn')}</p>}
            </Box>
            <Box open={gone !== null} title={t('rights.remove_title')} go={t('resources.remove')} danger pending={send.isPending} error={send.error} onClose={() => setGone(null)} onGo={() => send.mutate(gone!.sent)}>
                <p>{gone?.text}</p>
            </Box>
        </div>
    );
}
