import React, { useEffect, useState } from 'react';
import axios from 'axios';
import { useTranslation } from 'react-i18next';
import { useConfirm } from '../../components/useConfirm';
import { apiErrorMessage, authRequestOptions } from '../../services/apiHelpers';

type SwapRequest = {
  id: number;
  proposer_name: string;
  recipient_name: string;
  proposer_unit: string;
  recipient_unit: string;
  proposer_price: string;
  recipient_price: string;
  created_at: string;
  removable_at: string;
  can_remove: boolean;
};

const SeasonAllocationSwaps: React.FC<{ seasonId: number }> = ({ seasonId }) => {
  const { t, i18n } = useTranslation();
  const { confirm, dialog } = useConfirm();
  const [requests, setRequests] = useState<SwapRequest[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [busyId, setBusyId] = useState<number | null>(null);
  const [reload, setReload] = useState(0);

  useEffect(() => {
    const controller = new AbortController();
    setLoading(true);
    setError(null);
    axios.get<{ requests: SwapRequest[] }>(`/api/seasons/${seasonId}/allocation-swaps`, {
      ...authRequestOptions(), signal: controller.signal,
    })
      .then((response) => { if (!controller.signal.aborted) setRequests(response.data.requests); })
      .catch((err) => { if (!controller.signal.aborted) setError(apiErrorMessage(err, t('allocationSwap.ownerLoadFailed'))); })
      .finally(() => { if (!controller.signal.aborted) setLoading(false); });
    return () => controller.abort();
  }, [seasonId, reload, t]);

  const remove = async (item: SwapRequest) => {
    if (!(await confirm({
      message: t('allocationSwap.confirmOwnerRemove', { proposer: item.proposer_name, recipient: item.recipient_name }),
      confirmText: t('allocationSwap.ownerRemove'),
    }))) return;

    try {
      setBusyId(item.id);
      setError(null);
      await axios.delete(`/api/seasons/${seasonId}/allocation-swaps/${item.id}`, authRequestOptions());
      setRequests((current) => current.filter((request) => request.id !== item.id));
    } catch (err) {
      setError(apiErrorMessage(err, t('allocationSwap.ownerRemoveFailed')));
      setReload((value) => value + 1);
    } finally {
      setBusyId(null);
    }
  };

  const formatDate = (value: string) => new Date(value).toLocaleDateString(i18n.language);
  const formatMoney = (value: string) =>
    new Intl.NumberFormat(i18n.language, { style: 'currency', currency: 'CZK' }).format(Number(value));

  return (
    <section className="border rounded p-3 mb-4" aria-labelledby="season-allocation-swaps-heading">
      <h2 id="season-allocation-swaps-heading" className="h5">{t('allocationSwap.ownerTitle')}</h2>
      {loading && <div role="status">{t('common.loading')}</div>}
      {error && <div className="alert alert-danger" role="alert">{error}{' '}
        <button type="button" className="btn btn-sm btn-outline-danger" onClick={() => setReload((value) => value + 1)} disabled={busyId !== null}>
          {t('home.retry')}
        </button>
      </div>}
      {!loading && !error && requests.length === 0 && <p className="mb-0">{t('allocationSwap.noOwnerRequests')}</p>}
      {!loading && requests.length > 0 && (
        <ul className="list-group">
          {requests.map((item) => (
            <li key={item.id} className="list-group-item d-flex flex-wrap justify-content-between align-items-center gap-2">
              <div>
                <strong>{item.proposer_name} · {item.proposer_unit}</strong>
                <span> ↔ </span>
                <strong>{item.recipient_name} · {item.recipient_unit}</strong>
                <div className="small text-muted">
                  {t('allocationSwap.ownerPrices', {
                    proposer: formatMoney(item.proposer_price),
                    recipient: formatMoney(item.recipient_price),
                  })}
                </div>
                <div className="small text-muted">
                  {item.can_remove
                    ? t('allocationSwap.removableSince', { date: formatDate(item.removable_at) })
                    : t('allocationSwap.removableAfter', { date: formatDate(item.removable_at) })}
                </div>
              </div>
              <button type="button" className="btn btn-sm btn-outline-danger" disabled={!item.can_remove || busyId !== null}
                onClick={() => void remove(item)}>
                {busyId === item.id ? t('allocationSwap.removing') : t('allocationSwap.ownerRemove')}
              </button>
            </li>
          ))}
        </ul>
      )}
      {dialog}
    </section>
  );
};

export default SeasonAllocationSwaps;
