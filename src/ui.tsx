import { Button, Card, cn, Dialog, Spinner } from '@pterodactyl/sdk';
import { X } from 'lucide-react';
import { useId, type ReactNode } from 'react';
import { problem, type Tone } from './api';
import { useWords } from './words';
import { mark } from './mark';

export function Pending({ error, again }: { error: unknown; again: () => void }) {
    const { t } = useWords();
    return error ? (
        <div role='alert' className='cfxtl-problem'>
            <p>{problem(t, error)}</p>
            <Button isSecondary color='grey' onClick={again}>{t('again')}</Button>
        </div>
    ) : (
        <div className='cfxtl-waiting' role='status'><Spinner /></div>
    );
}

export function Wrong({ error }: { error: unknown }) {
    const { t } = useWords();
    return error ? <p role='alert' className='cfxtl-wrong'>{problem(t, error)}</p> : null;
}

export const Dot = ({ tone }: { tone: Tone }) => <span aria-hidden className={cn('cfxtl-dot', `cfxtl-dot-${tone}`)} />;

export function Section({ title, about, actions, children, className }: { title: string; about?: ReactNode; actions?: ReactNode; children: ReactNode; className?: string }) {
    return (
        <Card className={cn('cfxtl-card', className)} title={title} actions={actions}>
            {about && <p className='cfxtl-quiet cfxtl-about'>{about}</p>}
            {children}
        </Card>
    );
}

export const Small = ({ children, onClick, disabled, loading, primary, danger }: { children: ReactNode; onClick: () => void; disabled?: boolean; loading?: boolean; primary?: boolean; danger?: boolean }) =>
    primary || danger ? (
        <Button size='small' color={danger ? 'red' : undefined} disabled={disabled} isLoading={loading} onClick={onClick}>{children}</Button>
    ) : (
        <button type='button' className='cfxtl-btn' disabled={disabled || loading} aria-busy={loading || undefined} onClick={onClick}>{children}</button>
    );

/** One dialog for everything: a title, the content, "close" and at most one action. It stays open while it is being sent. */
export function Box({ open, title, go, danger, pending, disabled, error, onClose, onGo, children }: {
    open: boolean; title: string; go?: string; danger?: boolean; pending?: boolean; disabled?: boolean; error?: unknown;
    onClose: () => void; onGo?: () => void; children: ReactNode;
}) {
    const { t, dir } = useWords();
    return (
        <Dialog hideCloseIcon open={open} title={title} preventExternalClose={pending} onClose={() => !pending && onClose()}>
            <div ref={mark} className='cfxtl-form' dir={dir}>
                {children}
                <Wrong error={error} />
            </div>
            <button type='button' className='cfxtl-close' aria-label={t('close')} disabled={pending} onClick={onClose}><X aria-hidden /></button>
            <Dialog.Footer>
                <Button isSecondary color='grey' disabled={pending} onClick={onClose}>{t(go ? 'cancel' : 'close')}</Button>
                {go && onGo && <Button color={danger ? 'red' : undefined} disabled={disabled} isLoading={pending} onClick={onGo}>{go}</Button>}
            </Dialog.Footer>
        </Dialog>
    );
}

export function Field({ label, help, children }: { label: string; help?: ReactNode; children: (id: string) => ReactNode }) {
    const id = useId();
    return (
        <div className='cfxtl-field'>
            <label htmlFor={id}>{label}</label>
            {children(id)}
            {help && <p className='cfxtl-quiet'>{help}</p>}
        </div>
    );
}

export function Check({ label, checked, disabled, onChange }: { label: ReactNode; checked: boolean; disabled?: boolean; onChange: (on: boolean) => void }) {
    return (
        <label className='cfxtl-check'>
            <input type='checkbox' checked={checked} disabled={disabled} onChange={(event) => onChange(event.target.checked)} />
            <span>{label}</span>
        </label>
    );
}

export const Name = ({ children }: { children: ReactNode }) => <bdi>{children}</bdi>;

export const size = (bytes: number, locale: string) =>
    new Intl.NumberFormat(locale, { style: 'unit', unit: bytes < 1_000_000 ? 'kilobyte' : 'megabyte', maximumFractionDigits: 1 }).format(bytes < 1_000_000 ? bytes / 1000 : bytes / 1_000_000);

export const date = (value: string | number, locale: string) => new Intl.DateTimeFormat(locale, { day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' }).format(new Date(value));
