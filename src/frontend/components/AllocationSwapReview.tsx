import React, { useEffect, useState } from 'react';
import axios from 'axios';
import { useTranslation } from 'react-i18next';
import LocationLayoutViewer, { UnitAvailability } from './LocationLayoutViewer';
import RightDrawer from './RightDrawer';
import { apiErrorMessage, authRequestOptions } from '../services/apiHelpers';

type SwapDetails = {
  request: { id: number; season_name: string };
  location: {
    name: string;
    layout: { svg: string | null; image_url: string | null };
    units: Array<{
      id: number;
      code: string;
      category: string | null;
      availability: UnitAvailability;
      highlight: 'swap_proposer' | 'swap_recipient' | null;
      holders: string[];
    }>;
  };
  proposer: {
    name: string;
    current_unit: string;
    new_unit: string;
    current_price: string;
    new_price: string;
    settled: string;
    status: string;
  };
  recipient: {
    name: string;
    current_unit: string;
    new_unit: string;
    current_price: string;
    new_price: string;
    settled: string;
    status: string;
  };
};

const AllocationSwapReview: React.FC<{ requestId: number; onClose: () => void; onDone: () => void }> = ({
  requestId, onClose, onDone,
}) => {
  const { t, i18n } = useTranslation();
  const [data, setData] = useState<SwapDetails | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [loading, setLoading] = useState(true);
  const [busy, setBusy] = useState(false);
  const [imageError, setImageError] = useState(false);
  const [reload, setReload] = useState(0);

  useEffect(() => {
    const controller = new AbortController();
    setLoading(true);
    setData(null);
    setError(null);
    setImageError(false);
    axios.get<SwapDetails>(`/api/allocation-swaps/${requestId}`, { ...authRequestOptions(), signal: controller.signal })
      .then((response) => { if (!controller.signal.aborted) setData(response.data); })
      .catch((err) => { if (!controller.signal.aborted) setError(apiErrorMessage(err, t('allocationSwap.loadFailed'))); })
      .finally(() => { if (!controller.signal.aborted) setLoading(false); });
    return () => controller.abort();
  }, [requestId, reload, t]);

  const formatMoney = (value: string) =>
    new Intl.NumberFormat(i18n.language, { style: 'currency', currency: 'CZK' }).format(Number(value));

  const respond = async (action: 'accept' | 'reject') => {
    try {
      setBusy(true);
      setError(null);
      await axios.post(`/api/allocation-swaps/${requestId}/${action}`, {}, authRequestOptions());
      onDone();
    } catch (err) {
      setError(apiErrorMessage(err, t('allocationSwap.responseFailed')));
    } finally {
      setBusy(false);
    }
  };

  const mapUnits = data?.location.units.map((unit) => ({
    id: unit.id,
    code: unit.code,
    category: unit.category,
    availability: unit.highlight ?? unit.availability,
    tooltip: unit.holders.length ? unit.holders.join(', ') : undefined,
  })) ?? [];
  const hasLayout = Boolean(data?.location.layout.image_url && data.location.layout.svg && !imageError);

  return (
    <RightDrawer isOpen onClose={onClose} title={t('allocationSwap.reviewTitle')} closeText={t('adminUsers.close')}
      disableClose={busy} ariaLabel={t('allocationSwap.reviewTitle')} width="min(96vw, 850px)"
      footer={data && (
        <div className="d-flex justify-content-end gap-2">
          <button type="button" className="btn btn-outline-danger" onClick={() => void respond('reject')} disabled={busy}>
            {t('allocationSwap.reject')}
          </button>
          <button type="button" className="btn btn-primary" onClick={() => void respond('accept')} disabled={busy}>
            {busy ? t('adminUsers.saving') : t('allocationSwap.accept')}
          </button>
        </div>
      )}>
      {loading && <div role="status">{t('common.loading')}</div>}
      {error && <div className="alert alert-danger" role="alert">{error}{' '}
        <button type="button" className="btn btn-sm btn-outline-danger" onClick={() => setReload((value) => value + 1)} disabled={busy}>
          {t('home.retry')}
        </button>
      </div>}
      {data && (
        <>
          <h3 className="h6">{data.request.season_name} · {data.location.name}</h3>
          <div className="d-flex flex-wrap gap-3 mb-2">
            <span><span className="badge" style={{ backgroundColor: '#0d6efd' }}>■</span> {t('allocationSwap.proposerPlot')}</span>
            <span><span className="badge" style={{ backgroundColor: '#fd7e14' }}>■</span> {t('allocationSwap.recipientPlot')}</span>
          </div>
          {hasLayout && data.location.layout.image_url && data.location.layout.svg ? (
            <LocationLayoutViewer imageUrl={data.location.layout.image_url} svg={data.location.layout.svg}
              units={mapUnits} availability={mapUnits} onImageError={() => setImageError(true)} onInvalidSvg={() => setImageError(true)} />
          ) : <div className="alert alert-warning">{t('home.layoutUnavailable')}</div>}
          <div className="list-group mt-3">
            {(['proposer', 'recipient'] as const).map((side) => {
              const member = data[side];
              return (
                <div key={side} className="list-group-item">
                  <strong>{member.name}</strong>
                  <div>{t('allocationSwap.exchange', { current: member.current_unit, next: member.new_unit })}</div>
                  <div>{t('allocationSwap.priceDetails', {
                    old: formatMoney(member.current_price),
                    next: formatMoney(member.new_price),
                    paid: formatMoney(member.settled),
                  })}</div>
                  <div>{t('adminSeasonDetail.status')}: {t(`adminSeasonDetail.statuses.${member.status}`)}</div>
                </div>
              );
            })}
          </div>
          <p className="small text-muted mt-3 mb-0">{t('allocationSwap.acceptHint')}</p>
        </>
      )}
    </RightDrawer>
  );
};

export default AllocationSwapReview;
