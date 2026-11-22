import React, { useEffect, useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import LocationLayoutViewer, { UnitAvailability } from '../../components/LocationLayoutViewer';
import { getEndpoints } from '../../services/endpoints/endpoints';
import { Allocation, Location, Unit, UnitEnrollment, apiErrorMessage, authRequestOptions } from '../../services/apiHelpers';

type Props = {
  units: UnitEnrollment[];
  allocations: Allocation[];
  onUnitClick: (unitId: number) => void;
};

type LayoutData = {
  locationId: number;
  units: Unit[];
  layout: { svg: string | null; image_url: string | null };
};

const SeasonAllocationLayout: React.FC<Props> = ({ units, allocations, onUnitClick }) => {
  const { t } = useTranslation();
  const [locations, setLocations] = useState<Location[] | null>(null);
  const [locationId, setLocationId] = useState<number | null>(null);
  const [data, setData] = useState<LayoutData | null>(null);
  const [listError, setListError] = useState<string | null>(null);
  const [layoutError, setLayoutError] = useState<string | null>(null);
  const [imageError, setImageError] = useState(false);
  const [listReload, setListReload] = useState(0);
  const [layoutReload, setLayoutReload] = useState(0);

  const enrolledLocationIds = useMemo(() => new Set(units.map((unit) => unit.location_id)), [units]);
  const eligibleLocations = (locations ?? []).filter((location) => enrolledLocationIds.has(location.id));
  const selectedLocation = eligibleLocations.find((location) => location.id === locationId) ?? eligibleLocations[0];

  useEffect(() => {
    const controller = new AbortController();
    setLocations(null);
    setListError(null);
    getEndpoints().listLocations<{ data: { locations: Location[] } }>({ ...authRequestOptions(), signal: controller.signal })
      .then((response) => {
        if (!controller.signal.aborted) setLocations(response.data.locations);
      })
      .catch((error) => {
        if (!controller.signal.aborted) setListError(apiErrorMessage(error, t('adminSeasonDashboard.layoutLoadFailed')));
      });
    return () => controller.abort();
  }, [listReload, t]);

  useEffect(() => {
    if (!selectedLocation) return;
    const controller = new AbortController();
    const id = selectedLocation.id;
    setData(null);
    setLayoutError(null);
    setImageError(false);
    const options = { ...authRequestOptions(), signal: controller.signal };
    const endpoints = getEndpoints();
    Promise.all([
      endpoints.listUnitsOfALocation<{ data: { units: Unit[] } }>(id, options),
      endpoints.getLocationLayout<{ data: { layout: LayoutData['layout'] } }>(id, options),
    ]).then(([unitResponse, layoutResponse]) => {
      if (!controller.signal.aborted) {
        setData({ locationId: id, units: unitResponse.data.units, layout: layoutResponse.data.layout });
      }
    }).catch((error) => {
      if (!controller.signal.aborted) setLayoutError(apiErrorMessage(error, t('adminSeasonDashboard.layoutLoadFailed')));
    });
    return () => controller.abort();
  }, [selectedLocation?.id, layoutReload, t]);

  const displayUnits = useMemo(() => {
    if (!data || data.locationId !== selectedLocation?.id) return [];
    const enrollments = new Map(units.map((unit) => [unit.unit_id, unit]));
    const activeAllocations = new Map<number, string[]>();
    const cancellations = new Map<number, number>();
    for (const allocation of allocations) {
      if (allocation.status === 'cancelled') {
        cancellations.set(allocation.unit_season_id, (cancellations.get(allocation.unit_season_id) ?? 0) + 1);
        continue;
      }
      const names = activeAllocations.get(allocation.unit_season_id) ?? [];
      names.push(allocation.member_name);
      activeAllocations.set(allocation.unit_season_id, names);
    }

    return data.units.map((unit) => {
      const enrollment = enrollments.get(unit.id);
      const names = enrollment ? activeAllocations.get(enrollment.id) ?? [] : [];
      const availability: UnitAvailability = !enrollment ? 'not_enrolled' : names.length ? 'occupied' : 'available';
      const status = t(`home.unitAvailability.${availability}`);
      const cancelledCount = enrollment ? cancellations.get(enrollment.id) ?? 0 : 0;
      const tooltip = [
        names.length ? `${status}: ${names.join(', ')}` : status,
        ...(cancelledCount ? [t('adminSeasonDashboard.layoutCancellations', { count: cancelledCount })] : []),
      ].join('\n');
      return { ...unit, category: enrollment ? enrollment.category : unit.category, availability, tooltip };
    });
  }, [data, selectedLocation?.id, units, allocations, t]);

  return (
    <section className="mt-4" aria-labelledby="season-layout-heading">
      <h3 id="season-layout-heading" className="h6">{t('adminSeasonDashboard.layoutTitle')}</h3>
      {listError && (
        <div className="alert alert-danger" role="alert">
          {listError}{' '}
          <button type="button" className="btn btn-sm btn-outline-danger" onClick={() => setListReload((value) => value + 1)}>{t('home.retry')}</button>
        </div>
      )}
      {!locations && !listError && <div role="status">{t('common.loading')}</div>}
      {locations && eligibleLocations.length < enrolledLocationIds.size && (
        <div className="alert alert-warning" role="alert">{t('adminSeasonDashboard.layoutLocationsChanged')}</div>
      )}
      {locations && units.length === 0 && <p className="text-muted">{t('adminSeasonDashboard.layoutNoLocations')}</p>}
      {selectedLocation && (
        <>
          <label className="form-label" htmlFor="season-layout-location">{t('home.location')}</label>
          <select id="season-layout-location" className="form-select mb-3" value={selectedLocation.id} onChange={(event) => setLocationId(Number(event.target.value))}>
            {eligibleLocations.map((location) => <option key={location.id} value={location.id}>{location.name}</option>)}
          </select>
          {layoutError && (
            <div className="alert alert-danger" role="alert">
              {layoutError}{' '}
              <button type="button" className="btn btn-sm btn-outline-danger" onClick={() => setLayoutReload((value) => value + 1)}>{t('home.retry')}</button>
            </div>
          )}
          {(!data || data.locationId !== selectedLocation.id) && !layoutError && <div role="status">{t('common.loading')}</div>}
          {data && data.locationId === selectedLocation.id && (
            <>
              <div className="d-flex flex-wrap gap-3 mb-2">
                {(['available', 'occupied', 'not_enrolled'] as const).map((state) => (
                  <span key={state}>
                    <span aria-hidden="true" className={`badge ${state === 'available' ? 'bg-success' : state === 'occupied' ? 'bg-danger' : 'bg-secondary'}`}>■</span>{' '}
                    {t(`home.unitAvailability.${state}`)}
                  </span>
                ))}
              </div>
              {data.layout.image_url && data.layout.svg && !imageError ? (
                <LocationLayoutViewer imageUrl={data.layout.image_url} svg={data.layout.svg} units={displayUnits} availability={displayUnits} onUnitClick={onUnitClick}
                  onImageError={() => setImageError(true)} onInvalidSvg={() => setImageError(true)} />
              ) : <div className="alert alert-warning">{t('adminSeasonDashboard.layoutUnavailable')}</div>}
              <details className="mt-3">
                <summary>{t('adminSeasonDashboard.layoutUnitDetails')}</summary>
                <ul className="mb-0 mt-2">
                  {displayUnits.map((unit) => (
                    <li key={unit.id}>
                      {unit.availability === 'not_enrolled' ? unit.code : (
                        <button type="button" className="btn btn-link btn-sm p-0" onClick={() => onUnitClick(unit.id)}>{unit.code}</button>
                      )}
                      {unit.category ? ` · ${unit.category}` : ''}: {unit.tooltip}
                    </li>
                  ))}
                </ul>
              </details>
            </>
          )}
        </>
      )}
    </section>
  );
};

export default SeasonAllocationLayout;
