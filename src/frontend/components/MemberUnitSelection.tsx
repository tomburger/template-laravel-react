import React, { useEffect, useState } from 'react';
import axios from 'axios';
import { useTranslation } from 'react-i18next';
import LocationLayoutViewer, { UnitAvailability } from './LocationLayoutViewer';
import type { MemberAllocation } from './MemberAllocations';
import { apiErrorMessage, authRequestOptions } from '../services/apiHelpers';

type SelectionUnit = {
  id: number;
  code: string;
  category: string | null;
  unit_season_id: number | null;
  availability: UnitAvailability;
  occupants: string[];
};

type SelectionLocation = {
  id: number;
  name: string;
  layout: { svg: string | null; image_url: string | null };
  units: SelectionUnit[];
};

type Props = {
  season: { id: number; name: string };
  mode: 'select' | 'view';
  onBack: () => void;
  onAllocated: (allocation: MemberAllocation) => void;
};

const MemberUnitSelection: React.FC<Props> = ({ season, mode, onBack, onAllocated }) => {
  const { t } = useTranslation();
  const [locations, setLocations] = useState<SelectionLocation[]>([]);
  const [locationId, setLocationId] = useState<number | null>(null);
  const [selectedId, setSelectedId] = useState<number | null>(null);
  const [loading, setLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [imageError, setImageError] = useState(false);
  const [refresh, setRefresh] = useState(0);
  const [canAllocate, setCanAllocate] = useState(false);

  useEffect(() => {
    const controller = new AbortController();
    const load = async () => {
      try {
        setLoading(true);
        setError(null);
        const response = await axios.get<{ locations: SelectionLocation[]; can_allocate: boolean }>(`/api/user/seasons/${season.id}/units`, {
          ...authRequestOptions(), signal: controller.signal,
        });
        if (!controller.signal.aborted) {
          setLocations(response.data.locations);
          setCanAllocate(response.data.can_allocate);
          setLocationId((current) => response.data.locations.some((location) => location.id === current)
            ? current : response.data.locations[0]?.id ?? null);
          setSelectedId(null);
          setImageError(false);
        }
      } catch (err) {
        if (!controller.signal.aborted) setError(apiErrorMessage(err, t('home.unitsLoadFailed')));
      } finally {
        if (!controller.signal.aborted) setLoading(false);
      }
    };
    void load();
    return () => controller.abort();
  }, [season.id, refresh]);

  const location = locations.find((item) => item.id === locationId);
  const hasLayout = Boolean(location?.layout.image_url && location.layout.svg && !imageError);
  const selecting = mode === 'select' && canAllocate;
  const displayUnits = location?.units.map((unit) => ({
    ...unit,
    tooltip: `${t(`home.unitAvailability.${unit.availability}`)}${unit.occupants.length ? `: ${unit.occupants.join(', ')}` : ''}`,
  })) ?? [];
  const hasAvailableUnits = locations.some((item) => item.units.some((unit) => unit.availability === 'available'));
  const selected = location?.units.find((unit) => unit.id === selectedId && unit.availability === 'available');
  const allocate = async () => {
    if (!selecting || !selected?.unit_season_id || saving) return;
    try {
      setSaving(true);
      setError(null);
      const response = await axios.post<{ id: number; allocation: MemberAllocation }>(`/api/user/seasons/${season.id}/allocations`, { unit_season_id: selected.unit_season_id }, authRequestOptions());
      onAllocated(response.data.allocation);
    } catch (err) {
      setError(apiErrorMessage(err, t('home.allocateFailed')));
    } finally {
      setSaving(false);
    }
  };

  return (
    <section className="mt-4" aria-labelledby="unit-selection-heading">
      <button type="button" className="btn btn-link p-0 mb-3" onClick={onBack} disabled={saving}>← {t('home.backToOverview')}</button>
      <h3 id="unit-selection-heading" className="h5">{t(mode === 'select' ? 'home.selectUnitFor' : 'home.seasonMapFor', { season: season.name })}</h3>
      {error && (
        <div className="alert alert-danger" role="alert">
          {error}{' '}
          <button type="button" className="btn btn-sm btn-outline-danger" onClick={() => setRefresh((value) => value + 1)} disabled={saving}>
            {t('home.refreshUnits')}
          </button>
        </div>
      )}
      {loading && <div role="status">{t('common.loading')}</div>}
      {!loading && !error && mode === 'select' && !canAllocate && <div className="alert alert-warning">{t('home.selectionUnavailable')}</div>}
      {!loading && !error && selecting && !hasAvailableUnits && (
        <div className="alert alert-warning fs-5" role="alert">{t('home.noAvailableSeasonUnits')}</div>
      )}
      {!loading && !error && locations.length === 0 && <p>{t('home.noSeasonUnits')}</p>}
      {!loading && location && (
        <>
          <label htmlFor="selection-location" className="form-label">{t('home.location')}</label>
          <select id="selection-location" className="form-select mb-3" value={location.id} disabled={saving} onChange={(event) => {
            setLocationId(Number(event.target.value));
            setSelectedId(null);
            setImageError(false);
          }}>
            {locations.map((item) => <option key={item.id} value={item.id}>{item.name}</option>)}
          </select>
          <div className="d-flex flex-wrap gap-3 mb-2">
            {(['available', 'occupied', 'not_enrolled'] as const).map((state) => (
              <span key={state}>
                <span aria-hidden="true" className={`badge ${state === 'available' ? 'bg-success' : state === 'occupied' ? 'bg-danger' : 'bg-secondary'}`}>■</span>{' '}
                {t(`home.unitAvailability.${state}`)}
              </span>
            ))}
            {selecting && <span><span aria-hidden="true" className="badge bg-primary">■</span> {t('home.selectedUnit')}</span>}
          </div>
          {hasLayout && location.layout.image_url && location.layout.svg ? (
            <LocationLayoutViewer
              imageUrl={location.layout.image_url}
              svg={location.layout.svg}
              units={displayUnits}
              availability={displayUnits}
              selection={selecting ? { units: displayUnits, selectedId, onSelect: (id) => {
                if (!saving) setSelectedId((current) => current === id ? null : id);
              } } : undefined}
              onImageError={() => setImageError(true)}
              onInvalidSvg={() => setImageError(true)}
            />
          ) : <div className="alert alert-warning">{t('home.layoutUnavailable')}</div>}
          <details key={`${location.id}-${hasLayout}`} className="mt-3" open={!hasLayout}>
            <summary>{t('home.mapOccupants')}</summary>
            {displayUnits.some((unit) => unit.availability === 'occupied') ? (
              <ul className="mt-2">
                {displayUnits.filter((unit) => unit.availability === 'occupied').map((unit) => (
                  <li key={unit.id}>{unit.code}: {unit.occupants.length ? unit.occupants.join(', ') : t('home.unitAvailability.occupied')}</li>
                ))}
              </ul>
            ) : <p className="text-muted mt-2">{t('home.mapNoOccupants')}</p>}
          </details>
          {selecting && (
            <>
              <details key={`selection-${location.id}-${hasLayout}`} className="mt-3" open={!hasLayout}>
                <summary>{t('home.chooseAvailableUnit')}</summary>
                <fieldset className="mt-2" disabled={saving}>
                  <legend className="visually-hidden">{t('home.chooseAvailableUnit')}</legend>
                  {hasAvailableUnits && !location.units.some((unit) => unit.availability === 'available') && <p>{t('home.noAvailableUnits')}</p>}
                  {location.units.filter((unit) => unit.availability === 'available').map((unit) => (
                    <div key={unit.id} className="form-check">
                      <input className="form-check-input" type="radio" name="selected-unit" id={`selection-unit-${unit.id}`}
                        checked={selectedId === unit.id}
                        onClick={() => {
                          if (selectedId === unit.id) setSelectedId(null);
                        }}
                        onChange={() => setSelectedId(unit.id)} />
                      <label className="form-check-label" htmlFor={`selection-unit-${unit.id}`}>
                        {unit.code}{unit.category ? ` · ${unit.category}` : ''}
                      </label>
                    </div>
                  ))}
                </fieldset>
              </details>
              <button type="button" className="btn btn-primary mt-3" disabled={!selected || saving || Boolean(error)} onClick={() => void allocate()}>
                {saving ? t('home.allocating') : t('home.allocateUnit')}
              </button>
            </>
          )}
        </>
      )}
    </section>
  );
};

export default MemberUnitSelection;
