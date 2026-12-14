import React, { useEffect, useMemo, useState } from 'react';
import { Link } from 'react-router-dom';
import { useTranslation } from 'react-i18next';
import PageLayout from '../components/PageLayout';
import { useAuth } from '../context/AuthContext';
import { useConfirm } from '../components/useConfirm';
import RightDrawer from '../components/RightDrawer';
import TableFilters from '../components/TableFilters';
import TablePagination from '../components/TablePagination';
import SpreadsheetTools from '../components/SpreadsheetTools';
import { usePagination } from '../components/usePagination';
import { getEndpoints } from '../services/endpoints/endpoints';
import { Member, UserOption, apiErrorMessage, authRequestOptions } from '../services/apiHelpers';

const emptyForm = { user_id: '', first_name: '', last_name: '', phone_number: '', category: '' };

const AdminMembers: React.FC = () => {
  const { user } = useAuth();
  const { t } = useTranslation();
  const { confirm, dialog } = useConfirm();
  const { listMembers, listUsersThatAreNotMembersYet, createMember, updateMember, deleteMember } = getEndpoints();
  const [members, setMembers] = useState<Member[]>([]);
  const [candidates, setCandidates] = useState<UserOption[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [search, setSearch] = useState('');
  const [categoryFilter, setCategoryFilter] = useState('all');
  const [drawerOpen, setDrawerOpen] = useState(false);
  const [editing, setEditing] = useState<Member | null>(null);
  const [form, setForm] = useState(emptyForm);
  const [saving, setSaving] = useState(false);
  const [formError, setFormError] = useState<string | null>(null);

  const load = async () => {
    try {
      setLoading(true);
      setError(null);
      const membersResponse = await listMembers<{ data: { members: Member[] } }>(authRequestOptions());
      setMembers(membersResponse.data.members);
      if (user?.is_community_manager) {
        const candidatesResponse = await listUsersThatAreNotMembersYet<{ data: { users: UserOption[] } }>(authRequestOptions());
        setCandidates(candidatesResponse.data.users);
      }
    } catch (err) {
      setError(apiErrorMessage(err, t('adminMembers.loadFailed')));
    } finally {
      setLoading(false);
    }
  };

  useEffect(() => {
    load();
  }, []);

  const categories = useMemo(() => {
    const values = new Set(members.map((member) => member.category?.trim()).filter((value): value is string => !!value));
    if (categoryFilter.startsWith('category:')) values.add(categoryFilter.slice('category:'.length));
    return Array.from(values).sort((a, b) => a.localeCompare(b));
  }, [members, categoryFilter]);

  const filteredMembers = useMemo(() => {
    const searchText = search.trim().toLowerCase();
    return members.filter((member) => {
      const category = member.category?.trim() || '';
      const matchesCategory = categoryFilter === 'all'
        || (categoryFilter === 'none' ? category === '' : categoryFilter === `category:${category}`);
      const matchesSearch = [
        `${member.first_name} ${member.last_name}`,
        `${member.last_name} ${member.first_name}`,
        member.user_name,
        member.email,
        member.phone_number,
      ].some((value) => value?.toLowerCase().includes(searchText));
      return matchesCategory && matchesSearch;
    });
  }, [members, search, categoryFilter]);

  const { pageSize, currentPage, totalPages, startIndex, pageItems: pageMembers, setPage, setPageSize } = usePagination(filteredMembers);

  const openDrawer = (member: Member | null) => {
    setEditing(member);
    setForm(
      member
        ? {
            user_id: String(member.id),
            first_name: member.first_name,
            last_name: member.last_name,
            phone_number: member.phone_number ?? '',
            category: member.category ?? '',
          }
        : emptyForm
    );
    setFormError(null);
    setDrawerOpen(true);
  };

  const save = async () => {
    const data = {
      first_name: form.first_name.trim(),
      last_name: form.last_name.trim(),
      phone_number: form.phone_number.trim() || null,
      category: form.category.trim() || null,
    };
    try {
      setSaving(true);
      setFormError(null);
      if (editing) {
        await updateMember(editing.id, data, authRequestOptions());
      } else {
        await createMember({ ...data, user_id: Number(form.user_id) }, authRequestOptions());
      }
      setDrawerOpen(false);
      await load();
    } catch (err) {
      setFormError(apiErrorMessage(err, t('adminMembers.saveFailed')));
    } finally {
      setSaving(false);
    }
  };

  const remove = async (member: Member) => {
    if (!(await confirm({ message: t('adminMembers.confirmDelete', { name: `${member.first_name} ${member.last_name}` }), confirmText: t('common.delete') }))) return;
    try {
      setError(null);
      await deleteMember(member.id, authRequestOptions());
      await load();
    } catch (err) {
      setError(apiErrorMessage(err, t('adminMembers.deleteFailed')));
    }
  };

  const canSave =
    form.first_name.trim() !== '' && form.last_name.trim() !== '' && (editing !== null || form.user_id !== '');

  return (
    <PageLayout>
      <div className="card shadow-sm">
        <div className="card-body p-4 p-md-5">
          <p className="mb-2">
            <Link to="/" className="text-decoration-none">&larr; {t('adminMembers.back')}</Link>
          </p>
          <div className="d-flex flex-wrap align-items-center justify-content-between gap-3 mb-4">
            <div>
              <h1 className="h3 mb-1">{t('adminMembers.title')}</h1>
              <p className="text-muted mb-0">{t('adminMembers.subtitle')}</p>
            </div>
            {user?.is_community_manager && <button className="btn btn-dark btn-sm" onClick={() => openDrawer(null)}>
              {t('adminMembers.add')}
            </button>}
          </div>

          <TableFilters
            id="members"
            search={search}
            searchLabel={t('adminMembers.searchLabel')}
            searchPlaceholder={t('adminMembers.searchPlaceholder')}
            onSearchChange={(value) => { setSearch(value); setPage(1); }}
            filter={categoryFilter}
            filterLabel={t('adminMembers.categoryFilter')}
            filterOptions={[
              { value: 'all', label: t('adminMembers.allCategories') },
              { value: 'none', label: t('adminMembers.noCategory') },
              ...categories.map((category) => ({ value: `category:${category}`, label: category })),
            ]}
            onFilterChange={(value) => { setCategoryFilter(value); setPage(1); }}
          />

          <SpreadsheetTools
            baseUrl="/api/members/spreadsheet"
            title={t('adminMembers.title')}
            columns={[t('adminMembers.name'), t('common.email'), t('adminMembers.phone'), t('adminMembers.category')]}
            rows={filteredMembers.map((member) => [`${member.last_name} ${member.first_name}`, member.email ?? '', member.phone_number ?? '', member.category ?? ''])}
            memberIds={filteredMembers.map((member) => member.id)}
            canImport={!!user?.is_community_manager}
            loading={loading}
            onImported={load}
          />

          {error && <div className="alert alert-danger">{error}</div>}

          {loading ? (
            <div className="d-flex align-items-center" role="status">
              <div className="spinner-border spinner-border-sm me-2" aria-hidden="true" />
              <span>{t('common.loading')}</span>
            </div>
          ) : (
            <>
            <div className="table-responsive">
              <table className="table table-hover align-middle mb-0">
                <thead className="table-light">
                  <tr>
                    <th>{t('adminMembers.name')}</th>
                    <th>{t('common.email')}</th>
                    <th>{t('adminMembers.phone')}</th>
                    <th>{t('adminMembers.category')}</th>
                    <th className="text-end">{t('adminUsers.columns.actions')}</th>
                  </tr>
                </thead>
                <tbody>
                  {filteredMembers.length === 0 && (
                    <tr>
                      <td colSpan={5} className="text-center text-muted py-4">
                        {t(members.length === 0 ? 'adminMembers.empty' : 'adminMembers.noMatch')}
                      </td>
                    </tr>
                  )}
                  {pageMembers.map((member) => (
                    <tr key={member.id}>
                      <td>{member.last_name} {member.first_name}</td>
                      <td>{member.email}</td>
                      <td>{member.phone_number}</td>
                      <td>{member.category}</td>
                      <td className="text-end">
                        <div className="d-flex justify-content-end flex-wrap gap-2">
                          {user?.is_community_manager && <button className="btn btn-sm btn-dark" onClick={() => openDrawer(member)}>
                            {t('adminUsers.edit')}
                          </button>}
                          {user?.is_community_manager && <button className="btn btn-sm btn-outline-danger" onClick={() => remove(member)}>
                            {t('common.delete')}
                          </button>}
                        </div>
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
            <TablePagination
              id="members"
              pageSize={pageSize}
              currentPage={currentPage}
              totalPages={totalPages}
              startIndex={startIndex}
              total={filteredMembers.length}
              pageSizeLabel={t('adminMembers.pageSize')}
              summary="adminMembers.pageSummary"
              navigationLabel={t('adminMembers.pagination')}
              onPageChange={setPage}
              onPageSizeChange={setPageSize}
            />
            </>
          )}
        </div>
      </div>

      <RightDrawer
        isOpen={drawerOpen}
        onClose={() => setDrawerOpen(false)}
        title={editing ? t('adminMembers.edit') : t('adminMembers.add')}
        closeText={t('adminUsers.close')}
        disableClose={saving}
        ariaLabel={editing ? t('adminMembers.edit') : t('adminMembers.add')}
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
          <label className="form-label" htmlFor="member-user">{t('adminMembers.user')}</label>
          {editing ? (
            <input id="member-user" className="form-control" value={`${editing.user_name ?? ''} (${editing.email ?? ''})`} disabled />
          ) : (
            <>
              <select id="member-user" className="form-select" value={form.user_id} onChange={(e) => setForm({ ...form, user_id: e.target.value })}>
                <option value="">{t('adminMembers.selectUser')}</option>
                {candidates.map((user) => (
                  <option key={user.id} value={user.id}>{user.name} ({user.email})</option>
                ))}
              </select>
              {candidates.length === 0 && <div className="form-text">{t('adminMembers.noCandidates')}</div>}
            </>
          )}
        </div>
        <div className="mb-3">
          <label className="form-label" htmlFor="member-first-name">{t('adminMembers.firstName')}</label>
          <input id="member-first-name" className="form-control" value={form.first_name} onChange={(e) => setForm({ ...form, first_name: e.target.value })} />
        </div>
        <div className="mb-3">
          <label className="form-label" htmlFor="member-last-name">{t('adminMembers.lastName')}</label>
          <input id="member-last-name" className="form-control" value={form.last_name} onChange={(e) => setForm({ ...form, last_name: e.target.value })} />
        </div>
        <div className="mb-3">
          <label className="form-label" htmlFor="member-phone">{t('adminMembers.phone')}</label>
          <input id="member-phone" className="form-control" value={form.phone_number} onChange={(e) => setForm({ ...form, phone_number: e.target.value })} />
        </div>
        <div className="mb-3">
          <label className="form-label" htmlFor="member-category">{t('adminMembers.category')}</label>
          <input id="member-category" className="form-control" value={form.category} onChange={(e) => setForm({ ...form, category: e.target.value })} />
        </div>
      </RightDrawer>
      {dialog}
    </PageLayout>
  );
};

export default AdminMembers;
