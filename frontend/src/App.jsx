import { lazy, Suspense, useEffect } from 'react';
import { Navigate, Route, Routes, useLocation } from 'react-router';
import AdminLayout from './components/layout/AdminLayout';
import CustomerLayout from './components/layout/CustomerLayout';
import OwnerLayout from './components/layout/OwnerLayout';
import AppStatus from './components/pwa/AppStatus';
import ErrorBoundary from './components/ui/ErrorBoundary';
import { FullPageLoader } from './components/ui/PageStates';
import { ROLES } from './lib/roles';
import AuthPage from './pages/auth/AuthPage';
import Landing from './pages/Landing';
import NotFound from './pages/NotFound';
import { GuestOnly, RequireApproved, RequirePreferences, RequireRole, RequireUser } from './routes/guards';

/*
 * Pages are code-split: a visitor downloads the public pages and the layouts up front,
 * and each signed-in page's code only when it is first opened, so customers never
 * download the admin or owner screens (and vice versa). Recharts (admin dashboard) and
 * Leaflet (map) stay in their pages' chunks. Layouts show a loading panel meanwhile
 * (PageOutlet); pages outside a layout use the full-page loader below.
 */
const AccountSettings = lazy(() => import('./pages/AccountSettings'));
const AccountStatus = lazy(() => import('./pages/AccountStatus'));

const Chatbot = lazy(() => import('./pages/customer/Chatbot'));
const Discover = lazy(() => import('./pages/customer/Discover'));
const ExploreMap = lazy(() => import('./pages/customer/ExploreMap'));
const Favorites = lazy(() => import('./pages/customer/Favorites'));
const LearnedPreferences = lazy(() => import('./pages/customer/LearnedPreferences'));
const Personalization = lazy(() => import('./pages/customer/Personalization'));
const RestaurantDetails = lazy(() => import('./pages/customer/RestaurantDetails'));
const Restaurants = lazy(() => import('./pages/customer/Restaurants'));

const Dashboard = lazy(() => import('./pages/owner/Dashboard'));
const Insights = lazy(() => import('./pages/owner/Insights'));
const MyRestaurant = lazy(() => import('./pages/owner/MyRestaurant'));
const Performance = lazy(() => import('./pages/owner/Performance'));
const OwnerReviews = lazy(() => import('./pages/owner/Reviews'));

const AdminAccount = lazy(() => import('./pages/admin/AdminAccount'));
const Accounts = lazy(() => import('./pages/admin/Accounts'));
const ActivityLogs = lazy(() => import('./pages/admin/ActivityLogs'));
const AuthenticationLogs = lazy(() => import('./pages/admin/AuthenticationLogs'));
const AdminDashboard = lazy(() => import('./pages/admin/AdminDashboard'));
const AdminFoodCategories = lazy(() => import('./pages/admin/AdminFoodCategories'));
const AdminMenuItems = lazy(() => import('./pages/admin/AdminMenuItems'));
const AdminRestaurantDetails = lazy(() => import('./pages/admin/AdminRestaurantDetails'));
const AdminRestaurants = lazy(() => import('./pages/admin/AdminRestaurants'));
const AdminReviews = lazy(() => import('./pages/admin/AdminReviews'));
const ApplicationDetails = lazy(() => import('./pages/admin/ApplicationDetails'));
const Applications = lazy(() => import('./pages/admin/Applications'));

/** The old Analytics page is now the dashboard; keep bookmarked filter links working. */
function AnalyticsRedirect() {
  const { search } = useLocation();
  return <Navigate to={`/admin/dashboard${search}`} replace />;
}

function ScrollToTop() {
  const { pathname } = useLocation();

  useEffect(() => {
    window.scrollTo(0, 0);
  }, [pathname]);

  return null;
}

export default function App() {
  const { pathname } = useLocation();

  return (
    <>
      <ScrollToTop />
      <AppStatus />
      <ErrorBoundary resetKey={pathname}>
        <Suspense fallback={<FullPageLoader />}>
          <Routes>
            <Route index element={<Landing />} />

            <Route element={<GuestOnly />}>
              {/* One sliding Login/Register card for both paths, so switching animates instead of remounting.
                  AuthPage draws both forms itself, so the paths render nothing (element={null} says so
                  explicitly; leaving it out makes React Router warn about an "empty" leaf route). */}
              <Route element={<AuthPage />}>
                <Route path="login" element={null} />
                <Route path="register" element={null} />
              </Route>
              {/* Owner accounts are created by the System Admin; old links land on the customer form. */}
              <Route path="register/restaurant-owner" element={<Navigate to="/register" replace />} />
            </Route>

            {/* Pending, rejected and suspended accounts land here; approved users are sent home. */}
            <Route element={<RequireUser />}>
              <Route path="account-status" element={<AccountStatus />} />
            </Route>

            <Route element={<RequireRole role={ROLES.customer} />}>
              <Route element={<RequireApproved />}>
                <Route path="personalization" element={<Personalization />} />

                <Route element={<RequirePreferences />}>
                  <Route element={<CustomerLayout />}>
                    <Route path="discover" element={<Discover />} />
                    <Route path="explore" element={<ExploreMap />} />
                    <Route path="chatbot" element={<Chatbot />} />
                    <Route path="restaurants" element={<Restaurants />} />
                    <Route path="restaurants/:id" element={<RestaurantDetails />} />
                    <Route path="favorites" element={<Favorites />} />
                    <Route path="learned-preferences" element={<LearnedPreferences />} />
                    <Route path="account" element={<AccountSettings />} />
                  </Route>
                </Route>
              </Route>
            </Route>

            <Route path="owner" element={<RequireRole role={ROLES.restaurantOwner} />}>
              <Route element={<RequireApproved />}>
                <Route element={<OwnerLayout />}>
                  <Route path="dashboard" element={<Dashboard />} />
                  <Route path="insights" element={<Insights />} />
                  <Route path="restaurant" element={<MyRestaurant />} />
                  <Route path="reviews" element={<OwnerReviews />} />
                  <Route path="performance" element={<Performance />} />
                  <Route path="account" element={<AccountSettings />} />
                </Route>
              </Route>
            </Route>

            <Route path="admin" element={<RequireRole role={ROLES.admin} />}>
              <Route element={<RequireApproved />}>
                <Route element={<AdminLayout />}>
                  <Route path="dashboard" element={<AdminDashboard />} />
                  <Route path="applications" element={<Applications />} />
                  <Route path="applications/:id" element={<ApplicationDetails />} />
                  <Route path="restaurants" element={<AdminRestaurants />} />
                  <Route path="restaurants/:id" element={<AdminRestaurantDetails />} />
                  <Route path="menu-items" element={<AdminMenuItems />} />
                  <Route path="reviews" element={<AdminReviews />} />
                  <Route path="analytics" element={<AnalyticsRedirect />} />
                  <Route path="customers" element={<Accounts key="customers" role={ROLES.customer} />} />
                  <Route path="owners" element={<Accounts key="owners" role={ROLES.restaurantOwner} />} />
                  <Route path="food-categories" element={<AdminFoodCategories />} />
                  <Route path="activity-logs" element={<ActivityLogs />} />
                  <Route path="authentication-logs" element={<AuthenticationLogs />} />
                  <Route path="account" element={<AdminAccount />} />
                </Route>
              </Route>
            </Route>

            <Route path="*" element={<NotFound />} />
          </Routes>
        </Suspense>
      </ErrorBoundary>
    </>
  );
}
