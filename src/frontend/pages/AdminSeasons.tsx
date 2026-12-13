import React, { useEffect, useState } from 'react';
import axios from 'axios';
import { Link } from 'react-router-dom';
import { useTranslation } from 'react-i18next';
import PageLayout from '../components/PageLayout';
import { useAuth } from '../context/AuthContext';
import ContentEditorsSelector from '../components/ContentEditorsSelector';
import { useConfirm } from '../components/useConfirm';
import RightDrawer from '../components/RightDrawer';
import { getEndpoints } from '../services/endpoints/endpoints';
import { SEASON_STATUSES, OwnerInput, Season, SeasonStatus, UserOption, apiErrorMessage, authRequestOptions } from '../services/apiHelpers';
import type { CreateSeasonBody } from '../services/api.schemas';

const emptyForm: { name: string; variable_symbol_code: string; start_date: string; end_date: string; status: SeasonStatus; copy_from_season_id: string; allocation_expiry_days: string } = {
  name: '', variable_symbol_code: '', start_date: '', end_date: '', status: 'preparation', copy_from_season_id: '', allocation_expiry_days: '',
};

const AdminSeasons: React.FC = () => {
  const { user, refreshCurrentUserOwnership } = useAuth();
  const { t, i18n } = useTranslation();
  const { confirm, dialog } = useConfirm();
  const { listSeasons, createSeason, updateSeason, deleteSeason } = getEndpoints();
  const [seasons, setSeasons] = useState<Season[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const [statusFilter, setStatusFilter] = useState<SeasonStatus | 'all'>('all');
  const [drawerOpen, setDrawerOpen] = useState(false);
  const [editing, setEditing] = useState<Season | null>(null);
  const [form, setForm] = useState(emptyForm);
  const [owners, setOwners] = useState<UserOption[]>([]);
  const [saving, setSaving] = useState(false);
  const [formError, setFormError] = useState<string | null>(null);

  const load = async () => {
    try {
      setLoading(true);
      setError(null);
      const response = await listSeasons<{ data: { seasons: Season[] } }>(authRequestOptions());
      setSeasons(response.data.seasons);
    } catch (err) {
      setError(apiErrorMessage(err, t('adminSeasons.loadFailed')));
    } finally {
      setLoading(false);
    }
  };

  useEffect(() => {
    load();
  }, []);

  const formatDate = (value: string) => new Date(`${value}T00:00:00`).toLocaleDateString(i18n.language);

  const openDrawer = (season: Season | null) => {
    setEditing(season);
    setForm(
      season
        ? { name: season.name, variable_symbol_code: season.variable_symbol_code ?? '', start_date: season.start_date, end_date: season.end_date, status: season.status, copy_from_season_id: '', allocation_expiry_days: season.allocation_expiry_days?.toString() ?? '' }
        : emptyForm
    );
    setOwners(season?.owners ?? []);
    setFormError(null);
    setDrawerOpen(true);
  };

  const refreshAfterChange = async () => {
    await load();
    try {
      await refreshCurrentUserOwnership();
    } catch {
      setError(t('helpDrawer.ownershipRefreshFailed'));
    }
  };

  const save = async () => {
    const data: CreateSeasonBody & Partial<OwnerInput> & { variable_symbol_code: string | null; allocation_expiry_days: number | null } = {
      name: form.name.trim(), variable_symbol_code: form.variable_symbol_code || null, start_date: form.start_date, end_date: form.end_date, status: form.status,
      allocation_expiry_days: form.allocation_expiry_days ? Number(form.allocation_expiry_days) : null,
      ...(user?.is_content_manager ? { owner_ids: owners.map((owner) => owner.id) } : {}),
    };
    try {
      setSaving(true);
      setFormError(null);
      setNotice(null);
      if (editing) {
        await updateSeason(editing.id, data, authRequestOptions());
      } else {
        const response = await createSeason<{ data: { copied: { members: number; units: number } } }>(
          {
            ...data,
            ...(form.copy_from_season_id ? { copy_from_season_id: Number(form.copy_from_season_id) } : {}),
          },
          authRequestOptions()
        );
        if (form.copy_from_season_id) {
          setNotice(t('adminSeasons.copied', response.data.copied));
        }
      }
      setDrawerOpen(false);
      await refreshAfterChange();
    } catch (err) {
      setFormError(axios.isAxiosError(err) && err.response?.data?.errors?.variable_symbol_code
        ? t('adminSeasons.codeTaken')
        : apiErrorMessage(err, t('adminSeasons.saveFailed')));
    } finally {
      setSaving(false);
    }
  };

  const remove = async (season: Season) => {
    if (!(await confirm({ message: t('adminSeasons.confirmDelete', { name: season.name }), confirmText: t('common.delete') }))) return;
    try {
      setError(null);
      await deleteSeason(season.id, authRequestOptions());
      await refreshAfterChange();
    } catch (err) {
      setError(apiErrorMessage(err, t('adminSeasons.deleteFailed')));
    }
  };

  const validCode = /^[0-9]{2}$/.test(form.variable_symbol_code) || (!!editing && form.variable_symbol_code === '');
  const validExpiry = form.allocation_expiry_days === '' || (/^[0-9]+$/.test(form.allocation_expiry_days) && Number(form.allocation_expiry_days) >= 1 && Number(form.allocation_expiry_days) <= 3650);
  const canSave = form.name.trim() !== '' && validCode && validExpiry && form.start_date !== '' && form.end_date !== '' && (!user?.is_content_manager || owners.length > 0);
  const filteredSeasons = seasons.filter((season) => statusFilter === 'all' || season.status === statusFilter);

  return (
    <PageLayout>
      <div className="card shadow-sm">
        <div className="card-body p-4 p-md-5">
          <p className="mb-2">
            <Link to="/" className="text-decoration-none">&larr; {t('adminSeasons.back')}</Link>
          </p>
          <div className="d-flex flex-wrap align-items-center justify-content-between gap-3 mb-4">
            <div>
              <h1 className="h3 mb-1">{t('adminSeasons.title')}</h1>
              <p className="text-muted mb-0">{t('adminSeasons.subtitle')}</p>
            </div>
            {user?.is_content_manager && <button className="btn btn-dark btn-sm" onClick={() => openDrawer(null)}>
              {t('adminSeasons.add')}
            </button>}
          </div>

          <div className="row g-3 mb-4">
            <div className="col-md-4">
              <label className="form-label" htmlFor="season-filter">{t('adminSeasons.filter')}</label>
              <select id="season-filter" className="form-select" value={statusFilter} onChange={(event) => {
                const value = event.target.value;
                if (value === 'all') {
                  setStatusFilter(value);
                } else {
                  const status = SEASON_STATUSES.find((item) => item === value);
                  if (status) setStatusFilter(status);
                }
              }}>
                <option value="all">{t('adminSeasons.allSeasons')}</option>
                {SEASON_STATUSES.map((status) => (
                  <option key={status} value={status}>{t(`adminSeasons.statuses.${status}`)}</option>
                ))}
              </select>
            </div>
          </div>

          {error && <div className="alert alert-danger">{error}</div>}
          {notice && <div className="alert alert-success">{notice}</div>}

          {loading ? (
            <div className="d-flex align-items-center" role="status">
              <div className="spinner-border spinner-border-sm me-2" aria-hidden="true" />
              <span>{t('common.loading')}</span>
            </div>
          ) : (
            <div className="table-responsive">
              <table className="table table-hover align-middle mb-0">
                <thead className="table-light">
                  <tr>
                    <th>{t('adminSeasons.name')}</th>
                    <th>{t('adminSeasons.variableSymbolCode')}</th>
                    <th>{t('adminSeasons.startDate')}</th>
                    <th>{t('adminSeasons.endDate')}</th>
                    <th>{t('adminSeasons.status')}</th>
                    <th>{t('owners.label')}</th>
                    <th className="text-end">{t('adminUsers.columns.actions')}</th>
                  </tr>
                </thead>
                <tbody>
                  {filteredSeasons.length === 0 && (
                    <tr>
                      <td colSpan={7} className="text-center text-muted py-4">
                        {t(seasons.length === 0 ? 'adminSeasons.empty' : 'adminSeasons.noMatch')}
                      </td>
                    </tr>
                  )}
                  {filteredSeasons.map((season) => (
                    <tr key={season.id}>
                      <td>{season.name}</td>
                      <td>{season.variable_symbol_code ?? '—'}</td>
                      <td>{formatDate(season.start_date)}</td>
                      <td>{formatDate(season.end_date)}</td>
                      <td>{t(`adminSeasons.statuses.${season.status}`)}</td>
                      <td>{season.owners.length ? season.owners.map((owner) => owner.name).join(', ') : t('owners.none')}</td>
                      <td className="text-end">
                        <div className="d-flex justify-content-end flex-wrap gap-2">
                          {season.owners.some((owner) => owner.id === user?.id) && <Link to={`/admin/seasons/${season.id}`} className="btn btn-sm btn-outline-primary">
                            {t('adminSeasons.dashboard')}
                          </Link>}
                          {(user?.is_content_manager || season.owners.some((owner) => owner.id === user?.id)) && <button className="btn btn-sm btn-dark" onClick={() => openDrawer(season)}>
                            {t('adminUsers.edit')}
                          </button>}
                          {user?.is_content_manager && <button className="btn btn-sm btn-outline-danger" onClick={() => remove(season)}>
                            {t('common.delete')}
                          </button>}
                        </div>
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
        </div>
      </div>

      <RightDrawer
        isOpen={drawerOpen}
        onClose={() => setDrawerOpen(false)}
        title={editing ? t('adminSeasons.edit') : t('adminSeasons.add')}
        closeText={t('adminUsers.close')}
        disableClose={saving}
        ariaLabel={editing ? t('adminSeasons.edit') : t('adminSeasons.add')}
        footer={
          <div className="d-flex justify-content-end gap-2">
            <button type="button" className="btn btn-outline-secondary" onClick={() => setDrawerOpen(false)} disabled={saving}>
              {t('adminUsers.cancel')}
            </button>
            <button type="button" className="btn btn-dark" onClick={save} disabled={saving || !canSave}>
              {saving ? t('adminUsers.saving') : t('adminUsers.save')}
            </button>
          </div>
        }
      >
        {formError && <div className="alert alert-danger">{formError}</div>}
        <div className="mb-3">
          <label className="form-label" htmlFor="season-name">{t('adminSeasons.name')}</label>
          <input id="season-name" className="form-control" value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} />
        </div>
        <div className="mb-3">
          <label className="form-label" htmlFor="season-variable-symbol-code">{t('adminSeasons.variableSymbolCode')}</label>
          <input id="season-variable-symbol-code" className="form-control" value={form.variable_symbol_code} onChange={(e) => setForm({ ...form, variable_symbol_code: e.target.value })} inputMode="numeric" maxLength={2} aria-describedby="season-code-help" />
          <div id="season-code-help" className="form-text">{t('adminSeasons.codeHelp')}</div>
        </div>
        <div className="mb-3">
          <label className="form-label" htmlFor="season-start">{t('adminSeasons.startDate')}</label>
          <input id="season-start" type="date" className="form-control" value={form.start_date} onChange={(e) => setForm({ ...form, start_date: e.target.value })} />
        </div>
        <div className="mb-3">
          <label className="form-label" htmlFor="season-end">{t('adminSeasons.endDate')}</label>
          <input id="season-end" type="date" className="form-control" value={form.end_date} min={form.start_date} onChange={(e) => setForm({ ...form, end_date: e.target.value })} />
        </div>
        <div className="mb-3">
          <label className="form-label" htmlFor="season-expiry">{t('adminSeasons.expiryDays')}</label>
          <input id="season-expiry" type="number" min="1" max="3650" step="1" className="form-control" value={form.allocation_expiry_days} onChange={(e) => setForm({ ...form, allocation_expiry_days: e.target.value })} aria-describedby="season-expiry-help" />
          <div id="season-expiry-help" className="form-text">{t('adminSeasons.expiryHelp')}</div>
        </div>
        <div className="mb-3">
          <label className="form-label" htmlFor="season-status">{t('adminSeasons.status')}</label>
          <select id="season-status" className="form-select" value={form.status} onChange={(e) => {
            const status = SEASON_STATUSES.find((item) => item === e.target.value);
            if (status) setForm({ ...form, status });
          }}>
            {SEASON_STATUSES.map((status) => (
              <option key={status} value={status}>{t(`adminSeasons.statuses.${status}`)}</option>
            ))}
          </select>
        </div>
        <ContentEditorsSelector value={owners} onChange={setOwners} disabled={saving} readOnly={!user?.is_content_manager} label={t('owners.label')} emptyText={t('owners.none')} />
        {user?.is_content_manager && <div className="form-text mb-3">{t('owners.required')}</div>}
        {!editing && (
          <div className="mb-3">
            <label className="form-label" htmlFor="season-copy">{t('adminSeasons.copyFrom')}</label>
            <select id="season-copy" className="form-select" value={form.copy_from_season_id} onChange={(e) => setForm({ ...form, copy_from_season_id: e.target.value })}>
              <option value="">{t('adminSeasons.copyNone')}</option>
              {seasons.map((season) => (
                <option key={season.id} value={season.id}>{season.name}</option>
              ))}
            </select>
            <div className="form-text">{t('adminSeasons.copyHint')}</div>
          </div>
        )}
      </RightDrawer>
      {dialog}
    </PageLayout>
  );
};

export default AdminSeasons;
