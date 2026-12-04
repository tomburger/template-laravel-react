import React, { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { useTranslation } from 'react-i18next';
import PageLayout from '../components/PageLayout';
import { useAuth } from '../context/AuthContext';
import LocationEditDrawer from '../components/LocationEditDrawer';
import { useConfirm } from '../components/useConfirm';
import { getEndpoints } from '../services/endpoints/endpoints';
import { Location, apiErrorMessage, authRequestOptions } from '../services/apiHelpers';

const AdminLocations: React.FC = () => {
  const { user, refreshCurrentUserOwnership } = useAuth();
  const { t } = useTranslation();
  const { confirm, dialog } = useConfirm();
  const { listLocations, deleteLocation } = getEndpoints();
  const [locations, setLocations] = useState<Location[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [drawerOpen, setDrawerOpen] = useState(false);
  const [editing, setEditing] = useState<Location | null>(null);

  const load = async () => {
    try {
      setLoading(true);
      setError(null);
      const response = await listLocations<{ data: { locations: Location[] } }>(authRequestOptions());
      setLocations(response.data.locations);
    } catch (err) {
      setError(apiErrorMessage(err, t('adminLocations.loadFailed')));
    } finally {
      setLoading(false);
    }
  };

  useEffect(() => {
    load();
  }, []);

  const openDrawer = (location: Location | null) => {
    setEditing(location);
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

  const remove = async (location: Location) => {
    if (!(await confirm({ message: t('adminLocations.confirmDelete', { name: location.name }), confirmText: t('common.delete') }))) return;
    try {
      setError(null);
      await deleteLocation(location.id, authRequestOptions());
      await refreshAfterChange();
    } catch (err) {
      setError(apiErrorMessage(err, t('adminLocations.deleteFailed')));
    }
  };

  return (
    <PageLayout>
      <div className="card shadow-sm">
        <div className="card-body p-4 p-md-5">
          <p className="mb-2">
            <Link to="/" className="text-decoration-none">&larr; {t('adminLocations.back')}</Link>
          </p>
          <div className="d-flex flex-wrap align-items-center justify-content-between gap-3 mb-4">
            <div>
              <h1 className="h3 mb-1">{t('adminLocations.title')}</h1>
              <p className="text-muted mb-0">{t('adminLocations.subtitle')}</p>
            </div>
            {user?.is_content_manager && <button className="btn btn-dark btn-sm" onClick={() => openDrawer(null)}>
              {t('adminLocations.add')}
            </button>}
          </div>

          {error && <div className="alert alert-danger">{error}</div>}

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
                    <th>{t('adminLocations.name')}</th>
                    <th>{t('adminLocations.variableSymbolCode')}</th>
                    <th>{t('adminLocations.units')}</th>
                    <th>{t('owners.label')}</th>
                    <th className="text-end">{t('adminUsers.columns.actions')}</th>
                  </tr>
                </thead>
                <tbody>
                  {locations.length === 0 && (
                    <tr>
                      <td colSpan={5} className="text-center text-muted py-4">{t('adminLocations.empty')}</td>
                    </tr>
                  )}
                  {locations.map((location) => (
                    <tr key={location.id}>
                      <td>{location.name}</td>
                      <td>{location.variable_symbol_code ?? '—'}</td>
                      <td>{location.units_count}</td>
                      <td>{location.owners.length ? location.owners.map((owner) => owner.name).join(', ') : t('owners.none')}</td>
                      <td className="text-end">
                        <div className="d-flex justify-content-end flex-wrap gap-2">
                          <Link to={`/admin/locations/${location.id}`} className="btn btn-sm btn-primary">
                            {t('adminLocations.manageUnits')}
                          </Link>
                          <Link to={`/admin/locations/${location.id}/layout`} className="btn btn-sm btn-primary">
                            {t('adminLocations.layout')}
                          </Link>
                          {(user?.is_content_manager || location.owners.some((owner) => owner.id === user?.id)) && <button className="btn btn-sm btn-dark" onClick={() => openDrawer(location)}>
                            {t('adminUsers.edit')}
                          </button>}
                          {user?.is_content_manager && <button className="btn btn-sm btn-outline-danger" onClick={() => remove(location)}>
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

      {drawerOpen && (
        <LocationEditDrawer
          location={editing}
          onClose={() => setDrawerOpen(false)}
          onSaved={refreshAfterChange}
        />
      )}
      {dialog}
    </PageLayout>
  );
};

export default AdminLocations;
