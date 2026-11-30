import React, { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { useTranslation } from 'react-i18next';
import PageLayout from '../components/PageLayout';
import { apiErrorMessage, authRequestOptions } from '../services/apiHelpers';
import type { Payment } from '../services/apiHelpers';
import { getEndpoints } from '../services/endpoints/endpoints';

const AdminPayments: React.FC = () => {
  const { t } = useTranslation();
  const [payments, setPayments] = useState<Payment[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [refresh, setRefresh] = useState(0);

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
            <button type="button" className="btn btn-dark btn-sm" onClick={() => setRefresh((value) => value + 1)} disabled={loading}>
              {t('adminUsers.refresh')}
            </button>
          </div>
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
    </PageLayout>
  );
};

export default AdminPayments;
