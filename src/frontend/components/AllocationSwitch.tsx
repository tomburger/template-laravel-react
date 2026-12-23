import React, { useEffect, useState } from 'react';
import axios from 'axios';
import { useTranslation } from 'react-i18next';
import LocationLayoutViewer, { UnitAvailability } from './LocationLayoutViewer';
import RightDrawer from './RightDrawer';
import { apiErrorMessage, authRequestOptions } from '../services/apiHelpers';

type SwitchUnit = {
  id: number;
  code: string;
  category: string | null;
  unit_season_id: number | null;
  availability: UnitAvailability;
  current: boolean;
  holders: string[];
  price: string | null;
  swap: {
    allocation_id: number;
    recipient_name: string;
    recipient_current_price: string;
    recipient_settled: string;
    proposer_price: string;
    recipient_price: string;
    recipient_status: string;
    proposer_fingerprint: string;
    recipient_fingerprint: string;
  } | null;
};

type SwitchData = {
  location: { name: string; layout: { svg: string | null; image_url: string | null }; units: SwitchUnit[] };
  allocation: { unit_season_id: number; amount_due: string; status: string; settled: string };
};

const AllocationSwitch: React.FC<{ allocationId: number; onClose: () => void; onSwitched: () => void }> = ({
  allocationId, onClose, onSwitched,
}) => {
  const { t, i18n } = useTranslation();
  const [data, setData] = useState<SwitchData | null>(null);
  const [selectedId, setSelectedId] = useState<number | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [loading, setLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [imageError, setImageError] = useState(false);
  const [reload, setReload] = useState(0);

  useEffect(() => {
    const controller = new AbortController();
    setLoading(true);
    setError(null);
    setData(null);
    setSelectedId(null);
    setImageError(false);
    axios.get<SwitchData>(`/api/allocations/${allocationId}/switch`, { ...authRequestOptions(), signal: controller.signal })
      .then((response) => { if (!controller.signal.aborted) setData(response.data); })
      .catch((err) => { if (!controller.signal.aborted) setError(apiErrorMessage(err, t('plotSwitch.loadFailed'))); })
      .finally(() => { if (!controller.signal.aborted) setLoading(false); });
    return () => controller.abort();
  }, [allocationId, reload, t]);

  const units = data?.location.units.map((unit) => ({
    ...unit,
    availability: unit.current ? 'current' as const : unit.availability,
    selectable: unit.availability === 'available' && unit.price !== null || unit.swap !== null,
    tooltip: `${t(unit.current ? 'plotSwitch.current' : `home.unitAvailability.${unit.availability}`)}${unit.holders.length ? `: ${unit.holders.join(', ')}` : ''}`,
  })) ?? [];
  const selected = units.find((unit) => unit.id === selectedId && unit.selectable);
  const hasLayout = Boolean(data?.location.layout.image_url && data.location.layout.svg && !imageError);
  const formatMoney = (value: string | number) => new Intl.NumberFormat(i18n.language, { style: 'currency', currency: 'CZK' }).format(Number(value));
  const submit = async () => {
    if (!data || !selected?.unit_season_id || saving) return;
    try {
      setSaving(true);
      setError(null);
      if (selected.swap) {
        await axios.post(`/api/allocations/${allocationId}/swaps`, {
          recipient_allocation_id: selected.swap.allocation_id,
          proposer_fingerprint: selected.swap.proposer_fingerprint,
          recipient_fingerprint: selected.swap.recipient_fingerprint,
        }, authRequestOptions());
      } else if (selected.price !== null) {
        await axios.post(`/api/allocations/${allocationId}/switch`, {
          unit_season_id: selected.unit_season_id,
          expected_unit_season_id: data.allocation.unit_season_id,
          expected_amount_due: data.allocation.amount_due,
          expected_status: data.allocation.status,
          expected_settled: data.allocation.settled,
          expected_price: selected.price,
        }, authRequestOptions());
      }
      onSwitched();
    } catch (err) {
      setError(apiErrorMessage(err, t(selected.swap ? 'allocationSwap.proposalFailed' : 'plotSwitch.saveFailed')));
    } finally {
      setSaving(false);
    }
  };

  return (
    <RightDrawer isOpen onClose={onClose} title={t('plotSwitch.title')} closeText={t('adminUsers.close')}
      disableClose={saving} ariaLabel={t('plotSwitch.title')} width="min(96vw, 850px)">
      {loading && <div role="status">{t('common.loading')}</div>}
      {error && <div className="alert alert-danger" role="alert">{error}{' '}
        <button type="button" className="btn btn-sm btn-outline-danger" onClick={() => setReload((value) => value + 1)} disabled={saving}>{t('home.retry')}</button>
      </div>}
      {data && (
        <>
          <h3 className="h6">{data.location.name}</h3>
          <div className="d-flex flex-wrap gap-3 mb-2">
            {(['not_enrolled', 'occupied', 'current', 'available'] as const).map((state) => (
              <span key={state}><span aria-hidden="true" className={`badge ${state === 'not_enrolled' ? 'bg-secondary' : state === 'occupied' ? 'bg-danger' : state === 'current' ? '' : 'bg-success'}`}
                style={state === 'current' ? { backgroundColor: '#6f42c1' } : undefined}>■</span>{' '}
                {t(state === 'current' ? 'plotSwitch.current' : `home.unitAvailability.${state}`)}
              </span>
            ))}
          </div>
          {hasLayout && data.location.layout.image_url && data.location.layout.svg ? (
            <LocationLayoutViewer imageUrl={data.location.layout.image_url} svg={data.location.layout.svg} units={units}
              selection={{ units, selectedId, onSelect: (id) => {
                if (!saving && units.some((unit) => unit.id === id && unit.selectable)) setSelectedId(id);
              } }} onImageError={() => setImageError(true)} onInvalidSvg={() => setImageError(true)} />
          ) : <div className="alert alert-warning">{t('home.layoutUnavailable')}</div>}
          <details key={`switch-${hasLayout}`} className="mt-3" open={!hasLayout}>
            <summary>{t('plotSwitch.choose')}</summary>
            <fieldset className="mt-2" disabled={saving}>
              <legend className="visually-hidden">{t('plotSwitch.choose')}</legend>
              {units.map((unit) => (
                <div key={unit.id} className="form-check">
                  <input className="form-check-input" type="radio" name="switch-unit" id={`switch-unit-${unit.id}`}
                    disabled={!unit.selectable}
                    checked={selectedId === unit.id} onChange={() => setSelectedId(unit.id)} />
                  <label className="form-check-label" htmlFor={`switch-unit-${unit.id}`}>
                    {unit.code} · {unit.tooltip}{unit.availability === 'available' ? ` · ${unit.price === null ? t('plotSwitch.noPrice') : formatMoney(unit.price)}` : ''}
                    {unit.swap && ` · ${t('allocationSwap.swapWith', { name: unit.swap.recipient_name })}`}
                  </label>
                </div>
              ))}
            </fieldset>
          </details>
          {selected?.price !== null && selected && !selected.swap && (
            <div className="alert alert-info mt-3">
              <div>{t('home.selectedUnit')}: {selected.code}</div>
              <div>{t('plotSwitch.priceSummary', { old: formatMoney(data.allocation.amount_due), price: formatMoney(selected.price), paid: formatMoney(data.allocation.settled) })}</div>
              {Number(data.allocation.settled) > Number(selected.price) && <div>{t('plotSwitch.excess', { amount: formatMoney(Number(data.allocation.settled) - Number(selected.price)) })}</div>}
              <div>{t('plotSwitch.statusHint')}</div>
            </div>
          )}
          {selected?.swap && (
            <div className="alert alert-info mt-3">
              <div>{t('allocationSwap.proposalSummary', {
                proposer: formatMoney(selected.swap.proposer_price),
                recipient: formatMoney(selected.swap.recipient_price),
                name: selected.swap.recipient_name,
              })}</div>
              <div>{t('allocationSwap.proposerPaymentSummary', {
                old: formatMoney(data.allocation.amount_due),
                paid: formatMoney(data.allocation.settled),
                price: formatMoney(selected.swap.proposer_price),
              })}</div>
              <div>{t('allocationSwap.recipientPaymentSummary', {
                name: selected.swap.recipient_name,
                old: formatMoney(selected.swap.recipient_current_price),
                paid: formatMoney(selected.swap.recipient_settled),
                price: formatMoney(selected.swap.recipient_price),
              })}</div>
              <div>{t('plotSwitch.statusHint')}</div>
            </div>
          )}
          <button type="button" className="btn btn-primary mt-3" onClick={() => void submit()} disabled={!selected || saving || Boolean(error)}>
            {saving ? t('adminUsers.saving') : t(selected?.swap ? 'allocationSwap.propose' : 'plotSwitch.confirm')}
          </button>
        </>
      )}
    </RightDrawer>
  );
};

export default AllocationSwitch;
