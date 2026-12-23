import React, { useEffect, useState } from 'react';
import axios from 'axios';
import { useTranslation } from 'react-i18next';
import AllocationSwapReview from './AllocationSwapReview';
import { apiErrorMessage, authRequestOptions } from '../services/apiHelpers';

type SwapRequest = {
  id: number;
  season_name: string;
  proposer_name: string;
  recipient_name: string;
  proposer_unit: string;
  recipient_unit: string;
  proposer_price: string;
  recipient_price: string;
  direction: 'incoming' | 'outgoing';
};

const AllocationSwapInbox: React.FC<{ onChanged: () => void; refreshKey: number }> = ({ onChanged, refreshKey }) => {
  const { t, i18n } = useTranslation();
  const [requests, setRequests] = useState<SwapRequest[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [busyId, setBusyId] = useState<number | null>(null);
  const [reviewing, setReviewing] = useState<number | null>(null);
  const [reload, setReload] = useState(0);

  useEffect(() => {
    const controller = new AbortController();
    setLoading(true);
    setError(null);
    axios.get<{ requests: SwapRequest[] }>('/api/user/allocation-swaps', {
      ...authRequestOptions(), signal: controller.signal,
    })
      .then((response) => { if (!controller.signal.aborted) setRequests(response.data.requests); })
      .catch((err) => { if (!controller.signal.aborted) setError(apiErrorMessage(err, t('allocationSwap.loadFailed'))); })
      .finally(() => { if (!controller.signal.aborted) setLoading(false); });
    return () => controller.abort();
  }, [reload, refreshKey, t]);

  const formatMoney = (value: string) =>
    new Intl.NumberFormat(i18n.language, { style: 'currency', currency: 'CZK' }).format(Number(value));

  const withdraw = async (requestId: number) => {
    try {
      setBusyId(requestId);
      setError(null);
      await axios.post(`/api/allocation-swaps/${requestId}/withdraw`, {}, authRequestOptions());
      setRequests((current) => current.filter((item) => item.id !== requestId));
      onChanged();
    } catch (err) {
      setError(apiErrorMessage(err, t('allocationSwap.withdrawFailed')));
      setReload((value) => value + 1);
    } finally {
      setBusyId(null);
    }
  };

  return (
    <section className="mt-4" aria-labelledby="allocation-swap-heading">
      {loading && <div role="status">{t('common.loading')}</div>}
      {error && <div className="alert alert-danger" role="alert">{error}{' '}
        <button type="button" className="btn btn-sm btn-outline-danger" onClick={() => setReload((value) => value + 1)} disabled={busyId !== null}>
          {t('home.retry')}
        </button>
      </div>}
      {!loading && !error && requests.length > 0 && (
        <>
          <h3 id="allocation-swap-heading" className="h5">{t('allocationSwap.title')}</h3>
          <ul className="list-group">
            {requests.map((item) => (
              <li key={item.id} className="list-group-item">
                <div className="d-flex flex-wrap justify-content-between align-items-start gap-2">
                  <div>
                    <strong>{item.season_name}</strong>
                    <div>{item.direction === 'incoming'
                      ? t('allocationSwap.incomingSummary', { name: item.proposer_name, proposerUnit: item.proposer_unit, recipientUnit: item.recipient_unit })
                      : t('allocationSwap.outgoingSummary', { name: item.recipient_name, proposerUnit: item.proposer_unit, recipientUnit: item.recipient_unit })}</div>
                    <div>{t('allocationSwap.proposalPrices', {
                      proposerName: item.proposer_name,
                      proposer: formatMoney(item.proposer_price),
                      recipientName: item.recipient_name,
                      recipient: formatMoney(item.recipient_price),
                    })}</div>
                  </div>
                  <div className="d-flex gap-2">
                    {item.direction === 'incoming' ? (
                      <button type="button" className="btn btn-sm btn-primary" onClick={() => setReviewing(item.id)}>
                        {t('allocationSwap.review')}
                      </button>
                    ) : (
                      <button type="button" className="btn btn-sm btn-outline-danger" onClick={() => void withdraw(item.id)} disabled={busyId !== null}>
                        {busyId === item.id ? t('allocationSwap.withdrawing') : t('allocationSwap.withdraw')}
                      </button>
                    )}
                  </div>
                </div>
              </li>
            ))}
          </ul>
        </>
      )}
      {reviewing !== null && <AllocationSwapReview requestId={reviewing} onClose={() => setReviewing(null)} onDone={() => {
        setReviewing(null);
        setReload((value) => value + 1);
        onChanged();
      }} />}
    </section>
  );
};

export default AllocationSwapInbox;
