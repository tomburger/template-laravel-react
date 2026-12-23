import React, { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { getEndpoints } from '../../services/endpoints/endpoints';
import { Allocation, AvailableUnit, UnitEnrollment, authRequestOptions } from '../../services/apiHelpers';
import AllocationCell from './AllocationCell';
import EnrollmentCategoryDrawer from './EnrollmentCategoryDrawer';
import AllocationFilterSelect from './AllocationFilterSelect';
import { AllocationFilter, AllocationsByEnrollment, RunAction, matchesFilter } from './shared';

interface Props {
  seasonId: number;
  canEdit: boolean;
  canSwitch: boolean;
  busy: boolean;
  run: RunAction;
  enrollments: UnitEnrollment[];
  availableUnits: AvailableUnit[];
  allocationsByUnit: AllocationsByEnrollment;
  filter: AllocationFilter;
  onFilterChange: (filter: AllocationFilter) => void;
  onEditAllocation: (allocation: Allocation) => void;
  onSwitchAllocation: (allocation: Allocation) => void;
  onAllocate: (unitSeasonId: number) => void;
  onChanged: () => void;
  onConfirmRemove: (name: string) => Promise<boolean>;
}

const UnitsTab: React.FC<Props> = ({
  seasonId,
  canEdit,
  canSwitch,
  busy,
  run,
  enrollments,
  availableUnits,
  allocationsByUnit,
  filter,
  onFilterChange,
  onEditAllocation,
  onSwitchAllocation,
  onAllocate,
  onChanged,
  onConfirmRemove,
}) => {
  const { t } = useTranslation();
  const { enrollUnitInASeason, removeUnitEnrollmentFromASeason } = getEndpoints();
  const [selectedUnit, setSelectedUnit] = useState('');
  const [editing, setEditing] = useState<UnitEnrollment | null>(null);

  const visible = enrollments.filter((item) =>
    matchesFilter(filter, allocationsByUnit.get(item.id)?.some((allocation) => allocation.status !== 'cancelled') ?? false)
  );

  return (
    <>
      {canEdit && <div className="d-flex flex-wrap gap-2 mb-3">
        <select
          className="form-select w-auto"
          aria-label={t('adminSeasonDetail.selectUnit')}
          value={selectedUnit}
          onChange={(e) => setSelectedUnit(e.target.value)}
        >
          <option value="">{t('adminSeasonDetail.selectUnit')}</option>
          {availableUnits.map((unit) => (
            <option key={unit.id} value={unit.id}>
              {unit.location_name} / {unit.code}{unit.category ? ` (${unit.category})` : ''}
            </option>
          ))}
        </select>
        <button
          className="btn btn-dark btn-sm"
          disabled={busy || selectedUnit === ''}
          onClick={() =>
            run(
              () => enrollUnitInASeason(seasonId, { unit_id: Number(selectedUnit) }, authRequestOptions()),
              t('adminSeasonDetail.enrollFailed')
            )
          }
        >
          {t('adminSeasonDetail.enroll')}
        </button>
      </div>}
      <AllocationFilterSelect id="unit-allocation-filter" value={filter} onChange={onFilterChange} />
      <div className="table-responsive">
        <table className="table table-hover align-middle mb-0">
          <thead className="table-light">
            <tr>
              <th>{t('adminLocations.name')}</th>
              <th>{t('adminUnits.code')}</th>
              <th>{t('adminSeasonDetail.seasonCategory')}</th>
              <th>{t('adminSeasonDetail.allocation')}</th>
              <th className="text-end">{t('adminUsers.columns.actions')}</th>
            </tr>
          </thead>
          <tbody>
            {visible.length === 0 && (
              <tr>
                <td colSpan={5} className="text-center text-muted py-4">
                  {enrollments.length === 0 ? t('adminSeasonDetail.noUnits') : t('adminSeasonDetail.noMatches')}
                </td>
              </tr>
            )}
            {visible.map((item) => (
              <tr key={item.id}>
                <td>{item.location_name}</td>
                <td>{item.code}</td>
                <td>
                  {item.category || t('adminSeasonDashboard.noCategory')}
                  {(item.category || null) !== (item.unit_category || null) && (
                    <div className="small text-muted">
                      {t('adminSeasonDetail.unitCategoryValue', { category: item.unit_category || t('adminSeasonDashboard.noCategory') })}
                    </div>
                  )}
                </td>
                <td>
                  <AllocationCell
                    items={allocationsByUnit.get(item.id)}
                    label={(a) => a.member_name}
                    busy={busy}
                    canEdit={canEdit}
                    canSwitch={canSwitch}
                    canAllocate={!allocationsByUnit.get(item.id)?.some((allocation) => allocation.status !== 'cancelled')}
                    onEdit={onEditAllocation}
                    onSwitch={onSwitchAllocation}
                    onAllocate={() => onAllocate(item.id)}
                  />
                </td>
                <td className="text-end">
                  {canEdit && <button
                    className="btn btn-sm btn-dark"
                    disabled={busy}
                    onClick={() => setEditing(item)}
                  >
                    {t('adminUsers.edit')}
                  </button>}
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      </div>
      <EnrollmentCategoryDrawer
        seasonId={seasonId}
        kind="units"
        enrollment={editing}
        title={t('adminSeasonDetail.editUnitEnrollment')}
        name={editing ? `${editing.location_name} / ${editing.code}` : ''}
        currentCategory={editing?.unit_category ?? null}
        currentCategoryLabel="adminSeasonDetail.unitCategoryValue"
        onClose={() => setEditing(null)}
        onChanged={onChanged}
        onRemove={(id) => removeUnitEnrollmentFromASeason(seasonId, id, authRequestOptions())}
        onConfirmRemove={onConfirmRemove}
      />
    </>
  );
};

export default UnitsTab;
