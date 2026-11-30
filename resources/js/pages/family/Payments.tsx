import { router } from '@inertiajs/react';
import { FileDown, Info, Receipt } from 'lucide-react';
import { useState } from 'react';
import { EureAlert, EureCard, EureHumanDate } from '../../components/ui/eure';
import FamilyFinanceFrame, { type FinancePageProps } from '../../components/family/FamilyFinanceFrame';
import FamilyFinanceTable, { type FinanceColumn } from '../../components/family/FamilyFinanceTable';
import { formatFinanceMoney, paymentSearchText, type PaymentRow } from '../../components/family/finance-table';

type Props = FinancePageProps & { payments: { studentId: string; success: string | null; supervielleEnabled: boolean; rows: PaymentRow[] } };
type DisplayPaymentRow = PaymentRow & { stateLabel: string; requiresVerification: boolean };
const searchPayment = (row: DisplayPaymentRow) => `${paymentSearchText(row)} ${row.stateLabel}`;
const columns: FinanceColumn<DisplayPaymentRow>[] = [
    { key: 'reference', label: 'Comprobante', value: (row) => row.reference, render: (row) => row.pending ? null : <a href={row.url}>{row.reference || 'Ver comprobante'}</a>, className: 'finance-receipt' },
    { key: 'method', label: 'Forma de pago', value: (row) => row.method, render: (row) => row.method || '—', className: 'finance-description' },
    { key: 'state', label: 'Estado', value: (row) => row.stateLabel, render: (row) => <span className={`finance-state ${row.pending || row.requiresVerification ? 'is-today' : 'is-paid'}`}>{row.stateLabel}</span>, className: 'finance-status finance-payment-status' },
    { key: 'amount', label: 'Importe', value: (row) => row.amount, render: (row) => <strong>{formatFinanceMoney(row.amount)}</strong>, className: 'finance-money' },
    { key: 'date', label: 'Fecha', value: (row) => row.date ? Date.parse(row.date) : 0, render: (row) => <EureHumanDate value={row.date} />, className: 'finance-payment-date' },
    { key: 'download', label: 'Descarga', value: () => '', sortable: false, render: (row) => !row.pending && <a className="finance-download" href={row.url} aria-label={`Descargar comprobante ${row.reference}`}><FileDown size={18} />PDF</a>, className: 'finance-download-cell' },
];
export default function Payments(props: Props) {
    const { payments } = props;
    const [refreshing, setRefreshing] = useState(false);
    const refresh = () => {
        if (refreshing) return;
        setRefreshing(true);
        router.reload({ only: ['payments'], onFinish: () => setRefreshing(false) });
    };
    const rows: DisplayPaymentRow[] = payments.rows.map((row) => {
        const requiresVerification = row.pending || /\bPENDIENTE\b/i.test(row.reference);
        return {
            ...row,
            pending: requiresVerification,
            reference: requiresVerification ? '' : row.reference,
            requiresVerification,
            stateLabel: requiresVerification ? 'SUJETO A VERIFICACION' : 'Confirmado',
        };
    });
    return <FamilyFinanceFrame props={props} studentId={payments.studentId} section="payments">
        {payments.success && <EureAlert type="success" message={payments.success} />}
        <EureCard title="Pagos y comprobantes" icon={Receipt}>
            {payments.supervielleEnabled && <div className="finance-payment-notice" role="note" aria-busy={refreshing}>
                <Info size={18} aria-hidden="true" />
                <p><strong>Importante:</strong> los pagos en Supervielle pueden tardar unos minutos en visualizarse.{' '}
                    <button type="button" onClick={refresh} disabled={refreshing}>{refreshing ? 'Actualizando…' : 'Refrescar'}</button>
                </p>
            </div>}
            <FamilyFinanceTable rows={rows} columns={columns} searchText={searchPayment} caption="Pagos y comprobantes" emptyText="No hay pagos registrados" />
        </EureCard>
    </FamilyFinanceFrame>;
}
