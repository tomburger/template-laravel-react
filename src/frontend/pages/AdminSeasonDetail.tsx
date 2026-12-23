import React, { useEffect, useState } from 'react';
import { Link, useParams, useSearchParams } from 'react-router-dom';
import { useTranslation } from 'react-i18next';
import PageLayout from '../components/PageLayout';
import AllocationSwitch from '../components/AllocationSwitch';
import { useConfirm } from '../components/useConfirm';
import { useAuth } from '../context/AuthContext';
import { getEndpoints } from '../services/endpoints/endpoints';
import {
  Allocation,
  AvailableMember,
  AvailableUnit,
  MemberEnrollment,
  Season,
  UnitEnrollment,
  apiErrorMessage,
  authRequestOptions,
} from '../services/apiHelpers';
import AllocationEditDrawer from './seasonDetail/AllocationEditDrawer';
import AllocationCreateDrawer, { AllocationTarget } from './seasonDetail/AllocationCreateDrawer';
import MembersTab from './seasonDetail/MembersTab';
import UnitsTab from './seasonDetail/UnitsTab';
import SeasonAllocationSwaps from './seasonDetail/SeasonAllocationSwaps';
import { AllocationFilter, AllocationsByEnrollment } from './seasonDetail/shared';

type Tab = 'members' | 'units';

const AdminSeasonDetail: React.FC = () => {
  const { user } = useAuth();
  const { t, i18n } = useTranslation();
  const { confirm: confirmRemoval, dialog: removalDialog } = useConfirm();
  const seasonId = Number(useParams().seasonId);
  const [searchParams] = useSearchParams();
  const requestedTab = searchParams.get('tab');
  const {
    listSeasons,
    listMembersEnrolledInASeason,
    listMembersNotYetEnrolledInASeason,
    listUnitsEnrolledInASeason,
    listUnitsNotYetEnrolledInASeason,
    listAllocationsOfASeason,
  } = getEndpoints();

  const [tab, setTab] = useState<Tab>(requestedTab === 'units' ? 'units' : 'members');
  const [season, setSeason] = useState<Season | null>(null);
  const [memberEnrollments, setMemberEnrollments] = useState<MemberEnrollment[]>([]);
  const [availableMembers, setAvailableMembers] = useState<AvailableMember[]>([]);
  const [unitEnrollments, setUnitEnrollments] = useState<UnitEnrollment[]>([]);
  const [availableUnits, setAvailableUnits] = useState<AvailableUnit[]>([]);
  const [allocations, setAllocations] = useState<Allocation[]>([]);
  // Filters live here because reloading unmounts the tabs, which would reset local state
  const [memberFilter, setMemberFilter] = useState<AllocationFilter>('all');
  const [unitFilter, setUnitFilter] = useState<AllocationFilter>('all');
  const [allocationTarget, setAllocationTarget] = useState<AllocationTarget | null>(null);
  const [editingAllocation, setEditingAllocation] = useState<Allocation | null>(null);
  const [switchingAllocation, setSwitchingAllocation] = useState<Allocation | null>(null);
  const [allocationCreated, setAllocationCreated] = useState(false);
  const [loading, setLoading] = useState(true);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const canEdit = season?.id === seasonId && season.owners.some((owner) => owner.id === user?.id);

  const load = async () => {
    try {
      setLoading(true);
      setError(null);
      const options = authRequestOptions();
      const seasons = await listSeasons<{ data: { seasons: Season[] } }>(options);
      const selectedSeason = seasons.data.seasons.find((item) => item.id === seasonId) ?? null;
      const isOwner = selectedSeason?.owners.some((owner) => owner.id === user?.id) ?? false;
      if (!selectedSeason || !isOwner) {
        setSeason(null);
        setError(t(selectedSeason ? 'adminSeasonDetail.ownersOnly' : 'adminSeasonDashboard.notFound'));
        return;
      }
      const [members, units, allocationList] = await Promise.all([
        listMembersEnrolledInASeason<{ data: { enrollments: MemberEnrollment[] } }>(seasonId, options),
        listUnitsEnrolledInASeason<{ data: { enrollments: UnitEnrollment[] } }>(seasonId, options),
        listAllocationsOfASeason<{ data: { allocations: Allocation[] } }>(seasonId, options),
      ]);
      const [freeMembers, freeUnits] = await Promise.all([
        listMembersNotYetEnrolledInASeason<{ data: { members: AvailableMember[] } }>(seasonId, options),
        listUnitsNotYetEnrolledInASeason<{ data: { units: AvailableUnit[] } }>(seasonId, options),
      ]);
      setSeason(selectedSeason);
      setMemberEnrollments(members.data.enrollments);
      setAvailableMembers(freeMembers.data.members);
      setUnitEnrollments(units.data.enrollments);
      setAvailableUnits(freeUnits.data.units);
      setAllocations(allocationList.data.allocations);
    } catch (err) {
      setError(apiErrorMessage(err, t('adminSeasonDetail.loadFailed')));
    } finally {
      setLoading(false);
    }
  };

  useEffect(() => {
    load();
  }, [seasonId]);

  useEffect(() => {
    setTab(requestedTab === 'units' ? 'units' : 'members');
  }, [requestedTab]);

  // Runs a mutation, then reloads; shows the server message on failure
  const run = async (action: () => Promise<unknown>, fallback: string) => {
    try {
      setBusy(true);
      setError(null);
      await action();
      await load();
    } catch (err) {
      setError(apiErrorMessage(err, fallback));
    } finally {
      setBusy(false);
    }
  };

  const formatDate = (value: string) => new Date(`${value}T00:00:00`).toLocaleDateString(i18n.language);

  const groupAllocations = (key: 'member_season_id' | 'unit_season_id') => {
    const groups: AllocationsByEnrollment = new Map();
    allocations.forEach((item) => groups.set(item[key], [...(groups.get(item[key]) ?? []), item]));
    return groups;
  };

  return (
    <PageLayout>
      <div className="card shadow-sm">
        <div className="card-body p-4 p-md-5">
          <p className="mb-2">
            <Link to={`/admin/seasons/${seasonId}`} className="text-decoration-none">&larr; {t('adminSeasonDashboard.backToDashboard')}</Link>
          </p>
          <h1 className="h3 mb-1">{t('adminSeasonDetail.title', { season: canEdit ? season?.name : '' })}</h1>
          {season && canEdit && (
            <p className="text-muted">
              {formatDate(season.start_date)} – {formatDate(season.end_date)} · {t('adminSeasons.status')}: {t(`adminSeasons.statuses.${season.status}`)}
            </p>
          )}

          {error && <div className="alert alert-danger">{error}</div>}
          {loading && !canEdit && <div role="status">{t('common.loading')}</div>}

          {season && canEdit && <>
          <SeasonAllocationSwaps seasonId={seasonId} />
          <ul className="nav nav-tabs mb-3">
            <li className="nav-item">
              <button className={`nav-link ${tab === 'members' ? 'active' : ''}`} onClick={() => setTab('members')}>
                {t('adminSeasonDetail.membersTab')} ({memberEnrollments.length})
              </button>
            </li>
            <li className="nav-item">
              <button className={`nav-link ${tab === 'units' ? 'active' : ''}`} onClick={() => setTab('units')}>
                {t('adminSeasonDetail.unitsTab')} ({unitEnrollments.length})
              </button>
            </li>
          </ul>

          {loading ? (
            <div className="d-flex align-items-center" role="status">
              <div className="spinner-border spinner-border-sm me-2" aria-hidden="true" />
              <span>{t('common.loading')}</span>
            </div>
          ) : tab === 'members' ? (
            <MembersTab
              seasonId={seasonId}
              canEdit={canEdit}
              canSwitch={season.status === 'open' || season.status === 'reserved'}
              busy={busy}
              run={run}
              enrollments={memberEnrollments}
              availableMembers={availableMembers}
              allocationsByMember={groupAllocations('member_season_id')}
              filter={memberFilter}
              onFilterChange={setMemberFilter}
              onEditAllocation={(allocation) => {
                setAllocationCreated(false);
                setEditingAllocation(allocation);
              }}
              onSwitchAllocation={setSwitchingAllocation}
              onAllocate={(id) => setAllocationTarget({ kind: 'member', id })}
              onChanged={load}
              onConfirmRemove={(name) => confirmRemoval({
                message: t('adminSeasonDetail.confirmRemove', { name }),
                confirmText: t('adminSeasonDetail.remove'),
              })}
            />
          ) : (
            <UnitsTab
              seasonId={seasonId}
              canEdit={canEdit}
              canSwitch={season.status === 'open' || season.status === 'reserved'}
              busy={busy}
              run={run}
              enrollments={unitEnrollments}
              availableUnits={availableUnits}
              allocationsByUnit={groupAllocations('unit_season_id')}
              filter={unitFilter}
              onFilterChange={setUnitFilter}
              onEditAllocation={(allocation) => {
                setAllocationCreated(false);
                setEditingAllocation(allocation);
              }}
              onSwitchAllocation={setSwitchingAllocation}
              onAllocate={(id) => setAllocationTarget({ kind: 'unit', id })}
              onChanged={load}
              onConfirmRemove={(name) => confirmRemoval({
                message: t('adminSeasonDetail.confirmRemove', { name }),
                confirmText: t('adminSeasonDetail.remove'),
              })}
            />
          )}
          </>}
        </div>
      </div>

      <AllocationCreateDrawer
        seasonId={seasonId}
        target={allocationTarget}
        members={memberEnrollments}
        units={unitEnrollments}
        allocations={allocations}
        onClose={() => setAllocationTarget(null)}
        onCreated={(allocation) => {
          setAllocations((current) => [allocation, ...current]);
          setAllocationTarget(null);
          setAllocationCreated(true);
          setEditingAllocation(allocation);
        }}
      />
      <AllocationEditDrawer
        allocation={editingAllocation}
        canSwitch={false}
        newlyCreated={allocationCreated}
        onClose={() => setEditingAllocation(null)}
        onSaved={() => {
          setEditingAllocation(null);
          load();
        }}
        onConfirmDelete={(name) => confirmRemoval({
          message: t('adminSeasonDetail.confirmDeleteAllocation', { name }),
          confirmText: t('common.delete'),
        })}
        onAllocateMore={editingAllocation && (tab === 'members' || !allocations.some(
          (item) => item.unit_season_id === editingAllocation.unit_season_id && item.status !== 'cancelled'
        )) ? () => {
          setAllocationTarget(tab === 'members'
            ? { kind: 'member', id: editingAllocation.member_season_id }
            : { kind: 'unit', id: editingAllocation.unit_season_id });
          setEditingAllocation(null);
        } : undefined}
      />
      {switchingAllocation && <AllocationSwitch allocationId={switchingAllocation.id} onClose={() => setSwitchingAllocation(null)} onSwitched={() => {
        setSwitchingAllocation(null);
        void load();
      }} />}
      {removalDialog}
    </PageLayout>
  );
};

export default AdminSeasonDetail;
