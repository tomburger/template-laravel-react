import React, { useEffect, useState } from 'react';
import axios from 'axios';
import { Link } from 'react-router-dom';
import { useTranslation } from 'react-i18next';
import { useAuth } from '../context/AuthContext';
import PageLayout from '../components/PageLayout';
import DefaultAdminWarning from '../components/DefaultAdminWarning';
import MemberAllocations from '../components/MemberAllocations';
import AllocationSwapInbox from '../components/AllocationSwapInbox';
import type { MemberAllocation } from '../components/MemberAllocations';
import MemberPayment from '../components/MemberPayment';
import MemberSeasons from '../components/MemberSeasons';
import MemberUnitSelection from '../components/MemberUnitSelection';
import RightDrawer from '../components/RightDrawer';
import { Location, Season, apiErrorMessage, authRequestOptions } from '../services/apiHelpers';
import { getEndpoints } from '../services/endpoints/endpoints';

type MemberProfile = {
  first_name: string;
  last_name: string;
  phone_number: string | null;
  category: string | null;
};

type Profile = {
  name: string;
  member: MemberProfile | null;
};

const Home: React.FC = () => {
  const { user, isDefaultAdminActive, updateCurrentUserName, updateCurrentUserPrivacyConsent } = useAuth();
  const { t, i18n } = useTranslation();
  const [profile, setProfile] = useState<Profile | null>(null);
  const [loadingProfile, setLoadingProfile] = useState(true);
  const [loadError, setLoadError] = useState<string | null>(null);
  const [drawerOpen, setDrawerOpen] = useState(false);
  const [form, setForm] = useState({ name: '', first_name: '', last_name: '', phone_number: '' });
  const [join, setJoin] = useState(false);
  const [saving, setSaving] = useState(false);
  const [saveError, setSaveError] = useState<string | null>(null);
  const [saved, setSaved] = useState(false);
  const [ownedLocations, setOwnedLocations] = useState<Location[]>([]);
  const [ownedSeasons, setOwnedSeasons] = useState<Season[]>([]);
  const [loadingOwnedItems, setLoadingOwnedItems] = useState(false);
  const [ownedItemsError, setOwnedItemsError] = useState<string | null>(null);
  const [selectedSeason, setSelectedSeason] = useState<{ id: number; name: string; mode: 'select' | 'view' } | null>(null);
  const [paymentAllocation, setPaymentAllocation] = useState<MemberAllocation | null>(null);
  const [seasonsVersion, setSeasonsVersion] = useState(0);
  const [consenting, setConsenting] = useState(false);
  const [consentError, setConsentError] = useState<string | null>(null);
  const { listLocations, listSeasons } = getEndpoints();

  const loadProfile = async (signal?: AbortSignal) => {
    try {
      setLoadingProfile(true);
      setLoadError(null);
      const response = await axios.get<Profile>('/api/user/profile', { ...authRequestOptions(), signal });
      setProfile(response.data);
    } catch (err) {
      if (!signal?.aborted) {
        setLoadError(apiErrorMessage(err, t('home.profileLoadFailed')));
      }
    } finally {
      if (!signal?.aborted) {
        setLoadingProfile(false);
      }
    }
  };

  useEffect(() => {
    const controller = new AbortController();
    setProfile(null);
    setSelectedSeason(null);
    setPaymentAllocation(null);
    void loadProfile(controller.signal);
    return () => controller.abort();
  }, [user?.id]);

  useEffect(() => {
    const controller = new AbortController();
    const canLoadLocations = Boolean(user?.is_location_owner);
    const canLoadSeasons = Boolean(user?.is_season_owner);
    setOwnedLocations([]);
    setOwnedSeasons([]);

    if (!user || (!canLoadLocations && !canLoadSeasons)) {
      setLoadingOwnedItems(false);
      setOwnedItemsError(null);
      return () => controller.abort();
    }

    const loadOwnedItems = async () => {
      try {
        setLoadingOwnedItems(true);
        setOwnedItemsError(null);
        const [locationsResponse, seasonsResponse] = await Promise.all([
          canLoadLocations
            ? listLocations<{ data: { locations: Location[] } }>({ ...authRequestOptions(), signal: controller.signal })
            : Promise.resolve(null),
          canLoadSeasons
            ? listSeasons<{ data: { seasons: Season[] } }>({ ...authRequestOptions(), signal: controller.signal })
            : Promise.resolve(null),
        ]);
        if (!controller.signal.aborted) {
          setOwnedLocations(locationsResponse?.data.locations.filter((location) =>
            location.owners.some((owner) => owner.id === user.id)
          ) ?? []);
          setOwnedSeasons(seasonsResponse?.data.seasons.filter((season) =>
            season.owners.some((owner) => owner.id === user.id)
          ) ?? []);
        }
      } catch (err) {
        if (!controller.signal.aborted) {
          setOwnedItemsError(apiErrorMessage(err, t('home.ownedItemsLoadFailed')));
        }
      } finally {
        if (!controller.signal.aborted) {
          setLoadingOwnedItems(false);
        }
      }
    };

    void loadOwnedItems();
    return () => controller.abort();
  }, [user?.id, user?.is_location_owner, user?.is_season_owner]);

  const openEditor = (joinMembership = false) => {
    setForm({
      name: user?.name ?? '',
      first_name: profile?.member?.first_name ?? '',
      last_name: profile?.member?.last_name ?? '',
      phone_number: profile?.member?.phone_number ?? '',
    });
    setJoin(joinMembership);
    setSaveError(null);
    setSaved(false);
    setDrawerOpen(true);
  };

  const save = async () => {
    const member = profile?.member || join
      ? {
          first_name: form.first_name.trim(),
          last_name: form.last_name.trim(),
          phone_number: form.phone_number.trim() || null,
        }
      : undefined;

    try {
      setSaving(true);
      setSaveError(null);
      const response = await axios.put<Profile>(
        '/api/user/profile',
        { name: form.name.trim(), ...(member ? { member } : {}) },
        authRequestOptions(),
      );
      setProfile(response.data);
      updateCurrentUserName(response.data.name);
      setLoadError(null);
      setDrawerOpen(false);
      setSaved(true);
    } catch (err) {
      setSaveError(apiErrorMessage(err, t('home.profileSaveFailed')));
    } finally {
      setSaving(false);
    }
  };

  const acceptPrivacyConsent = async () => {
    if (!user || consenting) return;
    try {
      setConsenting(true);
      setConsentError(null);
      const response = await axios.post<{ privacy_consent_at: string }>(
        '/api/user/privacy-consent',
        { privacy_consent: true, language: i18n.resolvedLanguage ?? i18n.language },
        authRequestOptions(),
      );
      updateCurrentUserPrivacyConsent(user.id, response.data.privacy_consent_at);
    } catch (err) {
      setConsentError(apiErrorMessage(err, t('privacy.saveFailed')));
    } finally {
      setConsenting(false);
    }
  };

  const editingMember = Boolean(profile?.member || join);
  const canSave = form.name.trim() !== ''
    && (!editingMember || (form.first_name.trim() !== '' && form.last_name.trim() !== ''));
  const isOwner = user?.is_location_owner || user?.is_season_owner;
  const canReadContent = user?.is_admin || user?.is_content_manager || isOwner;
  const canReadUsers = canReadContent;
  const canManageCommunity = user?.is_community_manager || isOwner;
  const canManagePricing = user?.is_admin || user?.is_pricing_manager;
  const canAccessAdministration = Boolean(canReadUsers || canReadContent || canManageCommunity || canManagePricing);

  return (
    <PageLayout>
      <div className="row g-3 align-items-start">
        <div className="col-12 col-lg-8">
          <section className="card shadow-sm" aria-labelledby="home-membership-heading">
            <div className="card-body p-4">
              <h2 id="home-membership-heading" className="h4 mb-0">{t('header.welcome', { name: user?.name })}</h2>
              {user && !user.privacy_consent_at && (
                <div className="alert alert-info mt-3 mb-0">
                  <div>{t('privacy.statement')}</div>
                  {consentError && <div className="text-danger mt-2" role="alert">{consentError}</div>}
                  <button type="button" className="btn btn-sm btn-outline-primary mt-2" onClick={() => void acceptPrivacyConsent()} disabled={consenting}>
                    {consenting ? t('privacy.saving') : t('privacy.accept')}
                  </button>
                </div>
              )}
              {loadError && (
                <div className="alert alert-danger mt-3 mb-0" role="alert">
                  {loadError}{' '}
                  <button type="button" className="btn btn-sm btn-outline-danger" onClick={() => void loadProfile()}>
                    {t('home.retry')}
                  </button>
                </div>
              )}
              {loadingProfile && <div className="mt-3" role="status">{t('common.loading')}</div>}
              {!loadingProfile && !loadError && profile && !profile.member && (
                <div className="alert alert-warning mt-3 mb-0" role="alert">
                  <div>{t('home.notMember')}</div>
                  <button type="button" className="btn btn-sm btn-outline-dark mt-2" onClick={() => openEditor(true)}>
                    {t('home.becomeMember')}
                  </button>
                </div>
              )}
              {!loadingProfile && !loadError && profile?.member && (
                selectedSeason ? (
                  <MemberUnitSelection
                    season={selectedSeason}
                    mode={selectedSeason.mode}
                    onBack={() => setSelectedSeason(null)}
                    onAllocated={(allocation) => {
                      setSelectedSeason(null);
                      setPaymentAllocation(allocation);
                      setSeasonsVersion((version) => version + 1);
                    }}
                  />
                ) : paymentAllocation ? (
                  <MemberPayment allocation={paymentAllocation} onBack={() => setPaymentAllocation(null)} />
                ) : (
                  <>
                    <AllocationSwapInbox refreshKey={seasonsVersion} onChanged={() => setSeasonsVersion((version) => version + 1)} />
                    <MemberSeasons key={`seasons-${user?.id}-${seasonsVersion}`}
                      onSelectSeason={(season) => setSelectedSeason({ ...season, mode: 'select' })}
                      onViewMap={(season) => setSelectedSeason({ ...season, mode: 'view' })} />
                    <MemberAllocations key={`allocations-${user?.id}`} refreshKey={seasonsVersion} onCancelled={() => setSeasonsVersion((version) => version + 1)} onShowPayment={setPaymentAllocation} />
                  </>
                )
              )}
            </div>
          </section>
        </div>
        <aside className="col-12 col-lg-4" aria-labelledby={canAccessAdministration ? 'home-administration-heading' : 'home-profile-heading'}>
          <DefaultAdminWarning
            isDefaultAdminActive={isDefaultAdminActive}
            isCurrentUserAdmin={user?.is_admin}
          />
          {canAccessAdministration && (
            <section className="card shadow-sm mb-3" aria-labelledby="home-administration-heading">
              <div className="card-body p-3 p-lg-4">
                <h1 id="home-administration-heading" className="h4 mb-3">{t('home.administration')}</h1>
                <div className="d-flex flex-wrap gap-2">
                  {canReadUsers && <Link to="/admin/users" className="btn btn-outline-primary btn-sm">{t('admin.users')}</Link>}
                  {canReadContent && <Link to="/admin/locations" className="btn btn-outline-primary btn-sm">{t('admin.locationsAndUnits')}</Link>}
                  {canReadContent && <Link to="/admin/seasons" className="btn btn-outline-primary btn-sm">{t('admin.seasons')}</Link>}
                  {canManageCommunity && <Link to="/admin/members" className="btn btn-outline-primary btn-sm">{t('admin.members')}</Link>}
                  {canManagePricing && <Link to="/admin/pricing" className="btn btn-outline-primary btn-sm">{t('admin.pricing')}</Link>}
                  {canManagePricing && <Link to="/admin/payments" className="btn btn-outline-primary btn-sm">{t('admin.payments')}</Link>}
                </div>
                {isOwner && (
                  <div className="mt-3">
                    {loadingOwnedItems && <div role="status">{t('common.loading')}</div>}
                    {ownedItemsError && <div className="alert alert-danger mt-3 mb-0" role="alert">{ownedItemsError}</div>}
                    {!loadingOwnedItems && !ownedItemsError && ownedSeasons.length > 0 && (
                      <div className="mb-3">
                        <h2 className="h6 mb-2">{t('home.yourSeasons')}</h2>
                        <div className="d-flex flex-wrap gap-2">
                          {ownedSeasons.map((season) => (
                            <Link key={season.id} to={`/admin/seasons/${season.id}`} className="btn btn-outline-secondary btn-sm">
                              {season.name}
                            </Link>
                          ))}
                        </div>
                      </div>
                    )}
                    {!loadingOwnedItems && !ownedItemsError && ownedLocations.length > 0 && (
                      <div>
                        <h2 className="h6 mb-2">{t('home.yourLocations')}</h2>
                        <div className="d-flex flex-wrap gap-2">
                          {ownedLocations.map((location) => (
                            <Link key={location.id} to={`/admin/locations/${location.id}/layout`} className="btn btn-outline-secondary btn-sm">
                              {location.name}
                            </Link>
                          ))}
                        </div>
                      </div>
                    )}
                  </div>
                )}
              </div>
            </section>
          )}
          <section className="card shadow-sm" aria-labelledby="home-profile-heading">
            <div className="card-body p-3 p-lg-4">
              {saved && <div className="alert alert-success" role="status">{t('home.profileSaved')}</div>}

              <div>
                <div className="d-flex justify-content-between align-items-center gap-2">
                  <h2 id="home-profile-heading" className="h5 mb-0">{t('home.profile')}</h2>
                  <button type="button" className="btn btn-sm btn-dark" onClick={() => openEditor()} disabled={loadingProfile || !profile}>
                    {t('home.editProfile')}
                  </button>
                </div>
                <table className="table table-sm home-profile-table">
                  <tbody>
                    <tr><td><strong>{t('home.name')}</strong></td><td>{user?.name}</td></tr>
                    <tr><td><strong>{t('home.email')}</strong></td><td>{user?.email}</td></tr>
                    <tr>
                      <td><strong>{t('home.emailVerified')}</strong></td>
                      <td>
                        {user?.email_verified_at
                          ? <span className="badge bg-success">{t('common.yes')}</span>
                          : <span className="badge bg-warning">{t('common.no')}</span>}
                      </td>
                    </tr>
                    <tr>
                      <td><strong>{t('home.memberSince')}</strong></td>
                      <td>{user && new Date(user.created_at).toLocaleDateString(i18n.language)}</td>
                    </tr>
                    {profile?.member && (
                      <>
                        <tr><td><strong>{t('adminMembers.firstName')}</strong></td><td>{profile.member.first_name}</td></tr>
                        <tr><td><strong>{t('adminMembers.lastName')}</strong></td><td>{profile.member.last_name}</td></tr>
                        <tr><td><strong>{t('adminMembers.phone')}</strong></td><td>{profile.member.phone_number || '—'}</td></tr>
                        <tr><td><strong>{t('adminMembers.category')}</strong></td><td>{profile.member.category || '—'}</td></tr>
                      </>
                    )}
                  </tbody>
                </table>
              </div>
            </div>
          </section>
        </aside>
      </div>
      <RightDrawer
        isOpen={drawerOpen}
        onClose={() => setDrawerOpen(false)}
        title={t('home.editProfile')}
        ariaLabel={t('home.editProfile')}
        closeText={t('adminUsers.close')}
        disableClose={saving}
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
        {saveError && <div className="alert alert-danger" role="alert">{saveError}</div>}
        <div className="mb-3">
          <label className="form-label" htmlFor="profile-name">{t('home.displayName')}</label>
          <input id="profile-name" className="form-control" maxLength={255} value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} />
        </div>
        {profile && !profile.member && (
          <div className="form-check mb-3">
            <input id="profile-join" className="form-check-input" type="checkbox" checked={join} onChange={(e) => setJoin(e.target.checked)} />
            <label className="form-check-label" htmlFor="profile-join">{t('home.becomeMember')}</label>
          </div>
        )}
        {editingMember && (
          <>
            <h6>{t('home.memberDetails')}</h6>
            <div className="mb-3">
              <label className="form-label" htmlFor="profile-first-name">{t('adminMembers.firstName')}</label>
              <input id="profile-first-name" className="form-control" maxLength={100} value={form.first_name} onChange={(e) => setForm({ ...form, first_name: e.target.value })} />
            </div>
            <div className="mb-3">
              <label className="form-label" htmlFor="profile-last-name">{t('adminMembers.lastName')}</label>
              <input id="profile-last-name" className="form-control" maxLength={100} value={form.last_name} onChange={(e) => setForm({ ...form, last_name: e.target.value })} />
            </div>
            <div className="mb-3">
              <label className="form-label" htmlFor="profile-phone">{t('adminMembers.phone')}</label>
              <input id="profile-phone" className="form-control" maxLength={50} value={form.phone_number} onChange={(e) => setForm({ ...form, phone_number: e.target.value })} />
            </div>
            {profile?.member && (
              <div className="mb-3">
                <label className="form-label" htmlFor="profile-category">{t('adminMembers.category')}</label>
                <input id="profile-category" className="form-control" value={profile.member.category ?? ''} readOnly />
                <div className="form-text">{t('home.categoryManaged')}</div>
              </div>
            )}
          </>
        )}
      </RightDrawer>
    </PageLayout>
  );
};

export default Home;
