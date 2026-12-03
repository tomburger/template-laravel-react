import React, { useEffect, useMemo, useState } from 'react';
import { isAxiosError } from 'axios';
import { Link } from 'react-router-dom';
import PageLayout from '../components/PageLayout';
import { useAuth } from '../context/AuthContext';
import DefaultAdminWarning from '../components/DefaultAdminWarning';
import RightDrawer from '../components/RightDrawer';
import { getEndpoints } from '../services/endpoints/endpoints';
import { authRequestOptions } from '../services/apiHelpers';
import { useTranslation } from 'react-i18next';

type UserRow = {
  id: number;
  name: string;
  email: string;
  is_admin: boolean;
  is_content_manager: boolean;
  is_community_manager: boolean;
  is_pricing_manager: boolean;
  is_deactivated: boolean;
  has_member: boolean;
  email_verified_at: string | null;
  created_at: string;
};

type UsersResponse = {
  users: UserRow[];
};

type UpdateUserResponse = {
  user: UserRow;
  message?: string;
};

type FilterValue = 'all' | 'active' | 'deactivated' | 'verified' | 'pending-verification' | 'member' | 'non-member' | 'admin' | 'content-manager' | 'community-manager' | 'pricing-manager';

const FILTER_VALUES: FilterValue[] = ['all', 'active', 'deactivated', 'verified', 'pending-verification', 'member', 'non-member', 'admin', 'content-manager', 'community-manager', 'pricing-manager'];
const PAGE_SIZES = [10, 20, 30, 40, 50, 60, 70, 80, 90, 100];

const AdminUsers: React.FC = () => {
  const { user: currentUser, isDefaultAdminActive, setDefaultAdminActive, updateCurrentUserFlags } = useAuth();
  const { t, i18n } = useTranslation();
  const { listAllUsers, updateUserFlags, resendVerificationEmailForUseradmin } = getEndpoints();
  const [users, setUsers] = useState<UserRow[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const [search, setSearch] = useState('');
  const [filter, setFilter] = useState<FilterValue>('all');
  const [pageSize, setPageSize] = useState(10);
  const [page, setPage] = useState(1);
  const [busyUserId, setBusyUserId] = useState<number | null>(null);
  const [editingUser, setEditingUser] = useState<UserRow | null>(null);
  const [editFlags, setEditFlags] = useState({
    is_admin: false,
    is_content_manager: false,
    is_community_manager: false,
    is_pricing_manager: false,
    is_deactivated: false,
  });
  const [editError, setEditError] = useState<string | null>(null);

  const canEditUsers = currentUser?.is_admin === true;

  const loadUsers = async () => {
    try {
      setLoading(true);
      setError(null);
      const response = await listAllUsers<{ data: UsersResponse }>(authRequestOptions());
      setUsers(response.data.users);
      const defaultAdminActive = response.data.users.some((item) => item.id === 1 && !item.is_deactivated);
      setDefaultAdminActive(defaultAdminActive);
    } catch {
      setError(t('adminUsers.loadFailed'));
    } finally {
      setLoading(false);
    }
  };

  useEffect(() => {
    loadUsers();
  }, []);

  useEffect(() => {
    setEditError(null);
    if (editingUser) {
      setEditFlags({
        is_admin: editingUser.is_admin,
        is_content_manager: editingUser.is_content_manager,
        is_community_manager: editingUser.is_community_manager,
        is_pricing_manager: editingUser.is_pricing_manager,
        is_deactivated: editingUser.is_deactivated,
      });
    }
  }, [editingUser]);

  const filteredUsers = useMemo(() => {
    const searchText = search.trim().toLowerCase();

    return users.filter((user) => {
      const matchesSearch =
        searchText.length === 0
        || user.name.toLowerCase().includes(searchText)
        || user.email.toLowerCase().includes(searchText);

      if (!matchesSearch) {
        return false;
      }

      switch (filter) {
        case 'active':
          return !user.is_deactivated;
        case 'deactivated':
          return user.is_deactivated;
        case 'verified':
          return user.email_verified_at !== null;
        case 'pending-verification':
          return user.email_verified_at === null;
        case 'member':
          return user.has_member;
        case 'non-member':
          return !user.has_member;
        case 'admin':
          return user.is_admin;
        case 'content-manager':
          return user.is_content_manager;
        case 'community-manager':
          return user.is_community_manager;
        case 'pricing-manager':
          return user.is_pricing_manager;
        default:
          return true;
      }
    });
  }, [users, search, filter]);

  const totalPages = Math.max(1, Math.ceil(filteredUsers.length / pageSize));
  const currentPage = Math.min(page, totalPages);
  const startIndex = (currentPage - 1) * pageSize;
  const pageUsers = filteredUsers.slice(startIndex, startIndex + pageSize);

  useEffect(() => {
    setPage((previousPage) => Math.min(previousPage, totalPages));
  }, [totalPages]);

  const defaultAdminActiveFromUsers = useMemo(
    () => users.some((item) => item.id === 1 && !item.is_deactivated),
    [users],
  );

  const shouldShowDefaultAdminWarning = users.length > 0
    ? defaultAdminActiveFromUsers
    : isDefaultAdminActive;

  const handleSaveUser = async () => {
    if (!editingUser) {
      return;
    }

    try {
      setBusyUserId(editingUser.id);
      setError(null);
      setEditError(null);
      setNotice(null);

      const response = await updateUserFlags<{ data: UpdateUserResponse }>(
        editingUser.id,
        editFlags,
        authRequestOptions(),
      );

      setUsers((prevUsers) => (
        prevUsers.map((item) => (item.id === editingUser.id ? response.data.user : item))
      ));
      updateCurrentUserFlags(response.data.user);
      if (response.data.user.id === 1) {
        setDefaultAdminActive(!response.data.user.is_deactivated);
      }
      setNotice(response.data.message || t('adminUsers.updated'));
      setEditingUser(null);
    } catch (err) {
      const isOwnAdminRemoval = isAxiosError<{ code?: string }>(err)
        && err.response?.status === 403
        && err.response.data?.code === 'cannot_remove_own_admin';
      setEditError(t(isOwnAdminRemoval ? 'adminUsers.cannotRemoveOwnAdmin' : 'adminUsers.updateFailed'));
    } finally {
      setBusyUserId(null);
    }
  };

  const handleResendVerification = async (user: UserRow) => {
    try {
      setBusyUserId(user.id);
      setError(null);
      setNotice(null);

      await resendVerificationEmailForUseradmin(user.id, authRequestOptions());
      setNotice(t('adminUsers.resent', { email: user.email }));
    } catch {
            setError(t('adminUsers.resendFailed'));
    } finally {
      setBusyUserId(null);
    }
  };

  return (
    <PageLayout>
        <div className="row">
          <div className="col-12">
            <div className="card shadow-sm">
              <div className="card-body p-4 p-md-5">
                <DefaultAdminWarning
                  isDefaultAdminActive={shouldShowDefaultAdminWarning}
                  isCurrentUserAdmin={currentUser?.is_admin}
                  showActionButton={false}
                />
                <p className="mb-2">
                  <Link to="/" className="text-decoration-none">&larr; {t('adminUsers.back')}</Link>
                </p>
                <div className="d-flex flex-wrap align-items-center justify-content-between gap-3 mb-4">
                  <div>
                    <h1 className="h3 mb-1">                    {t('adminUsers.title')}</h1>
                                        <p className="text-muted mb-0">{t('adminUsers.subtitle')}</p>
                                      </div>
                                      <button className="btn btn-outline-secondary btn-sm" onClick={loadUsers} disabled={loading}>
                                        {t('adminUsers.refresh')}
                                      </button>
                                    </div>

                                    <div className="row g-3 mb-4">
                                      <div className="col-md-8">
                                        <label className="form-label" htmlFor="user-search">{t('adminUsers.searchLabel')}</label>
                                        <input
                                          id="user-search"
                                          className="form-control"
                                          placeholder={t('adminUsers.searchPlaceholder')}
                                          value={search}
                                          onChange={(event) => {
                                            setSearch(event.target.value);
                                            setPage(1);
                                          }}
                                        />
                                      </div>
                                      <div className="col-md-4">
                                        <label className="form-label" htmlFor="user-filter">{t('adminUsers.filter')}</label>
                                        <select
                                          id="user-filter"
                                          className="form-select"
                                          value={filter}
                                          onChange={(event) => {
                                            setFilter(event.target.value as FilterValue);
                                            setPage(1);
                                          }}
                                        >
                                          {FILTER_VALUES.map((value) => (
                                            <option key={value} value={value}>{t(`adminUsers.filters.${value}`)}</option>
                                          ))}
                                        </select>
                  </div>
                </div>

                {error && <div className="alert alert-danger">{error}</div>}
                {notice && <div className="alert alert-success">{notice}</div>}

                {loading ? (
                  <div className="d-flex align-items-center" role="status">
                    <div className="spinner-border spinner-border-sm me-2" aria-hidden="true" />
                    <span>{t('adminUsers.loadingUsers')}</span>
                  </div>
                ) : (
                  <>
                  <div className="table-responsive">
                    <table className="table table-hover align-middle mb-0">
                      <thead className="table-light">
                        <tr>
                          <th>{t('adminUsers.columns.name')}</th>
                          <th>{t('adminUsers.columns.email')}</th>
                          <th>{t('adminUsers.columns.status')}</th>
                          <th>{t('adminUsers.columns.role')}</th>
                          <th>{t('adminUsers.columns.member')}</th>
                          <th>{t('adminUsers.columns.created')}</th>
                          {canEditUsers && <th className="text-end">{t('adminUsers.columns.actions')}</th>}
                        </tr>
                      </thead>
                      <tbody>
                        {filteredUsers.length === 0 && (
                          <tr>
                            <td colSpan={canEditUsers ? 7 : 6} className="text-center text-muted py-4">{t('adminUsers.noMatch')}</td>
                          </tr>
                        )}

                        {pageUsers.map((user) => {
                          const isBusy = busyUserId === user.id;

                          return (
                            <tr key={user.id}>
                              <td>{user.name}</td>
                              <td>{user.email}</td>
                              <td>
                                {user.is_deactivated ? (
                                  <span className="badge bg-secondary">{t('adminUsers.deactivated')}</span>
                                ) : (
                                  <span className="badge bg-success">{t('adminUsers.active')}</span>
                                )}
                                <span className="ms-2">
                                  {user.email_verified_at ? (
                                    <span className="badge bg-primary">{t('adminUsers.verified')}</span>
                                  ) : (
                                    <span className="badge bg-warning text-dark">{t('adminUsers.pending')}</span>
                                  )}
                                </span>
                              </td>
                              <td>
                                <div className="d-flex flex-wrap gap-2">
                                  {user.is_admin && (
                                    <span className="badge bg-dark">{t('adminUsers.admin')}</span>
                                  )}
                                  {user.is_content_manager && (
                                    <span className="badge bg-info">{t('adminUsers.contentManager')}</span>
                                  )}
                                  {user.is_community_manager && (
                                    <span className="badge bg-success">{t('adminUsers.communityManager')}</span>
                                  )}
                                  {user.is_pricing_manager && (
                                    <span className="badge bg-warning text-dark">{t('adminUsers.pricingManager')}</span>
                                  )}
                                  {!user.is_admin && !user.is_content_manager && !user.is_community_manager && !user.is_pricing_manager && (
                                    <span className="badge bg-light text-dark border">{t('adminUsers.user')}</span>
                                  )}
                                </div>
                              </td>
                              <td>{user.has_member && <span className="badge bg-success">{t('adminUsers.memberYes')}</span>}</td>
                              <td>{new Date(user.created_at).toLocaleDateString(i18n.language)}</td>
                              {canEditUsers && (
                                <td className="text-end">
                                  <div className="d-flex justify-content-end flex-wrap gap-2">
                                    <button
                                      className="btn btn-sm btn-dark"
                                      onClick={() => setEditingUser(user)}
                                      disabled={isBusy}
                                    >
                                      {t('adminUsers.edit')}
                                    </button>
                                  </div>
                                </td>
                              )}
                            </tr>
                          );
                        })}
                      </tbody>
                    </table>
                  </div>
                  <div className="d-flex flex-wrap align-items-center justify-content-between gap-3 mt-3">
                    <div className="d-flex align-items-center gap-2">
                      <label htmlFor="users-page-size">{t('adminUsers.pageSize')}</label>
                      <select
                        id="users-page-size"
                        className="form-select form-select-sm w-auto"
                        value={pageSize}
                        onChange={(event) => {
                          setPageSize(Number(event.target.value));
                          setPage(1);
                        }}
                      >
                        {PAGE_SIZES.map((size) => <option key={size} value={size}>{size}</option>)}
                      </select>
                    </div>
                    <span aria-live="polite">
                      {t('adminUsers.pageSummary', {
                        start: filteredUsers.length === 0 ? 0 : startIndex + 1,
                        end: Math.min(startIndex + pageSize, filteredUsers.length),
                        total: filteredUsers.length,
                      })}
                    </span>
                    <nav className="d-flex align-items-center gap-2" aria-label={t('adminUsers.pagination')}>
                      <button type="button" className="btn btn-outline-secondary btn-sm" onClick={() => setPage(1)} disabled={currentPage === 1}>
                        {t('adminUsers.firstPage')}
                      </button>
                      <button type="button" className="btn btn-outline-secondary btn-sm" onClick={() => setPage(currentPage - 1)} disabled={currentPage === 1}>
                        {t('adminUsers.previousPage')}
                      </button>
                      <span aria-live="polite">{t('adminUsers.pageNumber', { page: currentPage, total: totalPages })}</span>
                      <button type="button" className="btn btn-outline-secondary btn-sm" onClick={() => setPage(currentPage + 1)} disabled={currentPage === totalPages}>
                        {t('adminUsers.nextPage')}
                      </button>
                      <button type="button" className="btn btn-outline-secondary btn-sm" onClick={() => setPage(totalPages)} disabled={currentPage === totalPages}>
                        {t('adminUsers.lastPage')}
                      </button>
                    </nav>
                  </div>
                  </>
                )}
              </div>
            </div>
          </div>
        </div>
        <RightDrawer
          isOpen={editingUser !== null}
          onClose={() => setEditingUser(null)}
          title={t('adminUsers.editUser')}
          subtitle={editingUser?.email}
          closeText={t('adminUsers.close')}
          disableClose={busyUserId === editingUser?.id}
          ariaLabel={t('adminUsers.editUser')}
          footer={
            <div className="d-flex justify-content-end gap-2">
              <button
                type="button"
                className="btn btn-outline-secondary"
                onClick={() => setEditingUser(null)}
                disabled={busyUserId === editingUser?.id}
              >
                {t('adminUsers.cancel')}
              </button>
              <button
                type="button"
                className="btn btn-dark"
                onClick={handleSaveUser}
                disabled={busyUserId === editingUser?.id}
              >
                {busyUserId === editingUser?.id ? t('adminUsers.saving') : t('adminUsers.save')}
              </button>
            </div>
          }
        >
          {editingUser && (
            <>
              {editError && <div className="alert alert-danger" role="alert">{editError}</div>}
              <div className="mb-4">
                <label className="form-label" htmlFor="edit-user-name">{t('adminUsers.name')}</label>
                <input id="edit-user-name" className="form-control" value={editingUser.name} readOnly />
              </div>
              <div className="mb-4">
                <label className="form-label" htmlFor="edit-user-email">{t('adminUsers.email')}</label>
                <input id="edit-user-email" type="email" className="form-control" value={editingUser.email} readOnly />
              </div>
              <div className="border rounded p-3 mb-4 bg-light-subtle">
                <div className="fw-semibold mb-3">{t('adminUsers.access')}</div>
                <div className="form-check form-switch mb-3">
                  <input
                    id="edit-user-admin"
                    className="form-check-input"
                    type="checkbox"
                    checked={editFlags.is_admin}
                    onChange={(event) => setEditFlags((flags) => ({ ...flags, is_admin: event.target.checked }))}
                    disabled={editingUser.id === 1 && !editingUser.is_admin}
                  />
                  <label className="form-check-label" htmlFor="edit-user-admin">{t('adminUsers.admin')}</label>
                  <div className="form-text">{t('adminUsers.adminDescription')}</div>
                </div>
                <div className="form-check form-switch mb-3">
                  <input
                    id="edit-user-content-manager"
                    className="form-check-input"
                    type="checkbox"
                    checked={editFlags.is_content_manager}
                    onChange={(event) => setEditFlags((flags) => ({ ...flags, is_content_manager: event.target.checked }))}
                  />
                  <label className="form-check-label" htmlFor="edit-user-content-manager">{t('adminUsers.contentManager')}</label>
                  <div className="form-text">{t('adminUsers.contentManagerDescription')}</div>
                </div>
                <div className="form-check form-switch mb-3">
                  <input
                    id="edit-user-community-manager"
                    className="form-check-input"
                    type="checkbox"
                    checked={editFlags.is_community_manager}
                    onChange={(event) => setEditFlags((flags) => ({ ...flags, is_community_manager: event.target.checked }))}
                  />
                  <label className="form-check-label" htmlFor="edit-user-community-manager">{t('adminUsers.communityManager')}</label>
                  <div className="form-text">{t('adminUsers.communityManagerDescription')}</div>
                </div>
                <div className="form-check form-switch">
                  <input
                    id="edit-user-pricing-manager"
                    className="form-check-input"
                    type="checkbox"
                    checked={editFlags.is_pricing_manager}
                    onChange={(event) => setEditFlags((flags) => ({ ...flags, is_pricing_manager: event.target.checked }))}
                  />
                  <label className="form-check-label" htmlFor="edit-user-pricing-manager">{t('adminUsers.pricingManager')}</label>
                  <div className="form-text">{t('adminUsers.pricingManagerDescription')}</div>
                </div>
              </div>
              <div className="border rounded p-3 mb-4 bg-light-subtle">
                <div className="fw-semibold mb-3">{t('adminUsers.accountStatus')}</div>
                <div className="form-check form-switch">
                  <input
                    id="edit-user-deactivated"
                    className="form-check-input"
                    type="checkbox"
                    checked={editFlags.is_deactivated}
                    onChange={(event) => setEditFlags((flags) => ({ ...flags, is_deactivated: event.target.checked }))}
                  />
                  <label className="form-check-label" htmlFor="edit-user-deactivated">{t('adminUsers.deactivateAccount')}</label>
                  <div className="form-text">{t('adminUsers.deactivateDescription')}</div>
                </div>
              </div>
              <div className="border rounded p-3">
                <div className="fw-semibold                 mb-1">{t('adminUsers.emailVerification')}</div>
                <p className="small text-muted mb-3">
                                  {editingUser.email_verified_at ? t('adminUsers.emailVerified') : t('adminUsers.emailAwaiting')}
                </p>
                <button
                  type="button"
                  className="btn btn-outline-primary btn-sm"
                  onClick={() => handleResendVerification(editingUser)}
                  disabled={busyUserId === editingUser.id || editingUser.email_verified_at !== null}
                >
                  {t('adminUsers.resendVerification')}
                </button>
              </div>
            </>
          )}
        </RightDrawer>
    </PageLayout>
  );
};

export default AdminUsers;
