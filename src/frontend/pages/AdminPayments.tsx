import React, { useEffect, useRef, useState } from 'react';
import { Link } from 'react-router-dom';
import { useTranslation } from 'react-i18next';
import PageLayout from '../components/PageLayout';
import { useConfirm } from '../components/useConfirm';
import { apiErrorMessage, authRequestOptions } from '../services/apiHelpers';
import type { Payment } from '../services/apiHelpers';
import { getEndpoints } from '../services/endpoints/endpoints';

const AdminPayments: React.FC = () => {
  const { t } = useTranslation();
  const { confirm, dialog } = useConfirm();
  const [payments, setPayments] = useState<Payment[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [refresh, setRefresh] = useState(0);
  const [settling, setSettling] = useState(false);
  const [importing, setImporting] = useState(false);
  const [importError, setImportError] = useState<string | null>(null);
  const [importResult, setImportResult] = useState<{
    imported: number; duplicates: number; errors: { line: number; message: string }[];
  } | null>(null);
  const fileInput = useRef<HTMLInputElement>(null);
  const [settleError, setSettleError] = useState<string | null>(null);
  const [result, setResult] = useState<{
    settled: number; confirmed: number; unmatched: number; ambiguous: number;
    cancelled: number; ineligible: number; fully_used: number; fully_covered: number; remaining: number;
  } | null>(null);

  const settle = async () => {
    if (settling || importing || loading) return;
    if (!(await confirm({ message: t('adminPayments.confirmSettle'), confirmText: t('adminPayments.settle') }))) return;
    try {
      setSettling(true);
      setSettleError(null);
      setResult(null);
      const response = await getEndpoints().settlePaymentsAgainstAllocations<{ data: NonNullable<typeof result> }>(
        authRequestOptions(),
      );
      setResult(response.data);
      setRefresh((value) => value + 1);
    } catch (err) {
      setSettleError(apiErrorMessage(err, t('adminPayments.settleFailed')));
    } finally {
      setSettling(false);
    }
  };

  const importCsv = async (event: React.ChangeEvent<HTMLInputElement>) => {
    const file = event.target.files?.[0];
    event.target.value = '';
    if (!file || importing || settling) return;
    try {
      setImporting(true);
      setImportError(null);
      setImportResult(null);
      const response = await getEndpoints().importFioCSVPayments<{
        data: { imported: number; duplicates: number; errors: { line: number; message: string }[] };
      }>({ file }, authRequestOptions());
      setImportResult(response.data);
      setRefresh((value) => value + 1);
    } catch (err) {
      setImportError(apiErrorMessage(err, t('adminPayments.importFailed')));
    } finally {
      setImporting(false);
    }
  };

  useEffect(() => {
    const controller = new AbortController();
    const load = async () => {
      try {
        setLoading(true);
        setError(null);
        const response = await getEndpoints().listPayments<{ data: { payments: Payment[] } }>({
          ...authRequestOptions(),
          signal: controller.signal,
        });
        if (!controller.signal.aborted) setPayments(response.data.payments);
      } catch (err) {
        if (!controller.signal.aborted) setError(apiErrorMessage(err, t('adminPayments.loadFailed')));
      } finally {
        if (!controller.signal.aborted) setLoading(false);
      }
    };

    void load();
    return () => controller.abort();
  }, [refresh]);

  return (
    <PageLayout mainClassName="flex-grow-1 container-fluid my-2">
      <div className="card shadow-sm">
        <div className="card-body p-4 p-md-5">
          <p className="mb-2">
            <Link to="/" className="text-decoration-none">&larr; {t('adminPricing.back')}</Link>
          </p>
          <div className="d-flex flex-wrap align-items-center justify-content-between gap-3 mb-4">
            <h1 className="h3 mb-0">{t('adminPayments.title')}</h1>
            <div className="d-flex flex-wrap gap-2">
              <input ref={fileInput} type="file" accept=".csv,text/csv" className="visually-hidden" tabIndex={-1} onChange={(event) => void importCsv(event)} />
              <button type="button" className="btn btn-outline-primary btn-sm" onClick={() => fileInput.current?.click()} disabled={loading || settling || importing}>
                {importing ? t('adminPayments.importing') : t('adminPayments.importCsv')}
              </button>
              <button type="button" className="btn btn-primary btn-sm" onClick={() => void settle()} disabled={loading || settling || importing}>
                {settling ? t('adminPayments.settling') : t('adminPayments.settle')}
              </button>
              <button type="button" className="btn btn-dark btn-sm" onClick={() => setRefresh((value) => value + 1)} disabled={loading || settling || importing}>
                {t('adminUsers.refresh')}
              </button>
            </div>
            {importError && <div className="alert alert-danger" role="alert">{importError}</div>}
            {importResult && (
              <div className={`alert ${importResult.errors.length ? 'alert-warning' : 'alert-success'}`} role="status">
                <div>{t('adminPayments.importResult', { imported: importResult.imported, duplicates: importResult.duplicates, errors: importResult.errors.length })}</div>
                {importResult.errors.length > 0 && (
                  <ul className="mb-0 mt-2">
                    {importResult.errors.map((item, index) => <li key={`${item.line}-${index}`}>{t('adminPayments.importRowError', item)}</li>)}
                  </ul>
                )}
              </div>
            )}
          </div>
          {settleError && <div className="alert alert-danger" role="alert">{settleError}</div>}
          {result && <div className="alert alert-info" role="status">{t('adminPayments.settleResult', result)}</div>}
          {error && <div className="alert alert-danger" role="alert">{error}</div>}
          {loading ? (
            <div role="status">{t('common.loading')}</div>
          ) : !error && (
            <div className="table-responsive">
              <table className="table table-hover align-middle mb-0">
                <thead className="table-light">
                  <tr>
                    <th scope="col">{t('adminPayments.columns.paid_at')}</th>
                    <th scope="col">{t('adminPayments.amountCurrency')}</th>
                    <th scope="col">{t('adminPayments.accountBank')}</th>
                    <th scope="col">{t('adminPayments.columns.variable_symbol')}</th>
                    <th scope="col">{t('adminPayments.columns.user_identification')}</th>
                    <th scope="col">{t('adminPayments.columns.message')}</th>
                  </tr>
                </thead>
                <tbody>
                  {payments.length === 0 && (
                    <tr><td colSpan={6} className="text-center text-muted py-4">{t('adminPayments.empty')}</td></tr>
                  )}
                  {payments.map((payment) => (
                    <tr key={payment.id}>
                      <td><Link to={`/admin/payments/${payment.id}`} aria-label={t('adminPayments.viewDetails', { id: payment.external_id })}>{payment.paid_at}</Link></td>
                      <td>{payment.amount}{payment.currency ? ` ${payment.currency}` : ''}</td>
                      <td>{[payment.counterparty_account, payment.counterparty_bank_code].filter(Boolean).join('/') || '—'}</td>
                      <td>{payment.variable_symbol ?? '—'}</td>
                      <td>{payment.user_identification ?? '—'}</td>
                      <td>{payment.message ?? '—'}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
        </div>
      </div>
      {dialog}
    </PageLayout>
  );
};

export default AdminPayments;
