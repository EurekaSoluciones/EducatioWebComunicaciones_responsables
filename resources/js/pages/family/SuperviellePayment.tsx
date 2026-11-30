import { ArrowRight, CircleCheck, CreditCard } from 'lucide-react';
import { router } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import { EureAlert, EureButtonPrimary, EureCard, EureHumanDate } from '../../components/ui/eure';
import FamilyFinanceFrame, { type FinancePageProps } from '../../components/family/FamilyFinanceFrame';
import { formatFinanceMoney } from '../../components/family/finance-table';

type Props = FinancePageProps & { payment: {
    studentId: string; amount: number; dueDate: string; dueLabel: string;
    submitUrl: string; backUrl: string; paymentsUrl: string; canContinue: boolean; published: boolean; error: string | null;
    paymentStatus: 'pending' | 'processing' | 'recorded' | 'review' | 'unavailable' | null;
    receipt: { amount: number | null; paidAt: string | null } | null;
} };

export default function SuperviellePayment(props: Props) {
    const { payment } = props;
    const student = props.portal.students.find((item) => item.id === payment.studentId)!;
    const [busy, setBusy] = useState(false);
    const [checking, setChecking] = useState(true);
    const [refreshFailed, setRefreshFailed] = useState(false);
    const submitting = useRef(false);
    const canContinue = payment.canContinue && !payment.error && !checking && !refreshFailed;
    useEffect(() => {
        let active = true;
        let refreshing = false;
        const refresh = () => {
            if (refreshing) return;
            refreshing = true;
            submitting.current = false;
            setBusy(false); setChecking(true); setRefreshFailed(false);
            let succeeded = false;
            // Refresh both Inertia history restores and browser back/forward cache restores.
            // This GET reads our ledger; it never publishes or contacts the bank.
            router.reload({ only: ['payment'],
                onSuccess: () => { succeeded = true; },
                onFinish: () => {
                    refreshing = false;
                    if (active) { setChecking(false); setRefreshFailed(!succeeded); }
                },
            });
        };
        const restore = (event: PageTransitionEvent) => { if (event.persisted) refresh(); };
        window.addEventListener('pageshow', restore);
        refresh();
        return () => { active = false; window.removeEventListener('pageshow', restore); };
    }, []);

    const received = !checking && !refreshFailed && payment.paymentStatus === 'recorded';
    const statusMessage = payment.paymentStatus === 'recorded'
        ? 'El pago ya fue registrado. Podés consultar su estado en Mis pagos.'
        : payment.paymentStatus === 'processing'
            ? 'El banco confirmó el pago y estamos completando su registro. No vuelvas a pagarlo.'
            : payment.paymentStatus === 'review'
                ? 'Este pago requiere revisión de la institución. Consultá Mis pagos y comunicate con administración antes de volver a pagar.'
                : payment.paymentStatus === 'unavailable'
                    ? 'No pudimos consultar el estado del pago. Revisá Mis pagos o intentá recargar esta página antes de continuar.'
                    : 'Si ya pagaste, la confirmación puede demorar. Revisá Mis pagos antes de intentarlo nuevamente.';

    return <FamilyFinanceFrame props={props} studentId={payment.studentId} section="account">
        <EureCard title={checking ? 'Consultando solicitud de pago…' : received ? 'Recibimos tu pago' : payment.published ? 'Ya generaste un enlace de pago' : 'Confirmar pago con Supervielle'} icon={received ? CircleCheck : CreditCard} className="finance-payment-confirm"
            description={received ? 'El pago fue registrado. Podés consultar su estado en Mis pagos.' : payment.published ? 'Desde acá podés revisar tus pagos o volver a cuenta corriente.' : 'Revisá los datos antes de continuar al sitio del banco.'}>
            {checking && <p role="status">Actualizando el estado de la solicitud…</p>}
            {refreshFailed && <EureAlert type="warning" message="No pudimos actualizar el estado. Recargá esta página antes de continuar con el pago." />}
            {payment.error && <EureAlert type="warning" message={payment.error} />}
            {!checking && !refreshFailed && payment.published && !received && <EureAlert type="warning" message={statusMessage} />}
            <dl className="finance-payment-details">
                <div><dt>Estudiante</dt><dd>{student.name}</dd></div>
                <div><dt>{received ? 'Importe recibido' : payment.published ? 'Importe del enlace' : 'Importe a pagar'}</dt><dd className="finance-payment-amount">{received ? payment.receipt?.amount != null ? formatFinanceMoney(payment.receipt.amount) : '—' : formatFinanceMoney(payment.amount)}</dd></div>
                {received
                    ? <div><dt>Fecha del pago</dt><dd><EureHumanDate value={payment.receipt?.paidAt} /></dd></div>
                    : <div><dt>Vencimiento del enlace</dt><dd><time dateTime={payment.dueDate}>{payment.dueLabel}</time></dd></div>}
            </dl>
            {!payment.published && <p>El pago se completa en Supervielle. Continuar no confirma que el importe haya sido abonado.</p>}
            <form method="post" action={payment.submitUrl} onSubmit={(event) => {
                if (submitting.current || !canContinue) { event.preventDefault(); return; }
                submitting.current = true; setBusy(true);
            }}>
                <input type="hidden" name="_token" value={props.csrfToken} />
                {payment.published && <a className="eureui-button-primary" href={payment.paymentsUrl}>Ver mis pagos</a>}
                <a className="eureui-button-secondary" href={payment.backUrl}>Volver a cuenta corriente</a>
                {payment.published ? canContinue && <button className="finance-payment-resume" type="submit" disabled={busy}>
                    {busy ? 'Abriendo Supervielle…' : 'Retomar el pago'}
                </button> : <EureButtonPrimary type="submit" disabled={busy || !canContinue} aria-disabled={busy || !canContinue} aria-busy={busy}>
                    {busy ? 'Abriendo Supervielle…' : 'Continuar a Supervielle'}
                    <ArrowRight size={17} aria-hidden="true" />
                </EureButtonPrimary>}
            </form>
            {busy && <p role="status">Esperá mientras preparamos el acceso al banco.</p>}
        </EureCard>
    </FamilyFinanceFrame>;
}
