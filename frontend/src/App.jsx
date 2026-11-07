import { lazy, Suspense, useEffect } from 'react';
import { Navigate, Route, Routes, useLocation } from 'react-router';
import AdminLayout from './components/layout/AdminLayout';
import CustomerLayout from './components/layout/CustomerLayout';
import OwnerLayout from './components/layout/OwnerLayout';
import { LoadingPanel } from './components/ui/PageStates';
import { ROLES } from './lib/roles';
import AccountSettings from './pages/AccountSettings';
import AccountStatus from './pages/AccountStatus';
import AdminAccount from './pages/admin/AdminAccount';
import Accounts from './pages/admin/Accounts';
import ActivityLogs from './pages/admin/ActivityLogs';
import AdminDashboard from './pages/admin/AdminDashboard';
import AdminAnalytics from './pages/admin/AdminAnalytics';
import AdminFoodCategories from './pages/admin/AdminFoodCategories';
import AdminMenuItems from './pages/admin/AdminMenuItems';
import AdminRestaurantDetails from './pages/admin/AdminRestaurantDetails';
import AdminRestaurants from './pages/admin/AdminRestaurants';
import AdminReviews from './pages/admin/AdminReviews';
import ApplicationDetails from './pages/admin/ApplicationDetails';
import Applications from './pages/admin/Applications';
import Login from './pages/auth/Login';
import Register from './pages/auth/Register';
import Chatbot from './pages/customer/Chatbot';
import Discover from './pages/customer/Discover';
import Favorites from './pages/customer/Favorites';
import Personalization from './pages/customer/Personalization';
import RestaurantDetails from './pages/customer/RestaurantDetails';
import Restaurants from './pages/customer/Restaurants';
import Landing from './pages/Landing';
import NotFound from './pages/NotFound';
import Dashboard from './pages/owner/Dashboard';
import Insights from './pages/owner/Insights';
import MyRestaurant from './pages/owner/MyRestaurant';
import Performance from './pages/owner/Performance';
import OwnerReviews from './pages/owner/Reviews';
import { GuestOnly, RequireApproved, RequirePreferences, RequireRole, RequireUser } from './routes/guards';

// Leaflet is only downloaded when the map is opened.
const ExploreMap = lazy(() => import('./pages/customer/ExploreMap'));

function ScrollToTop() {
  const { pathname } = useLocation();

  useEffect(() => {
    window.scrollTo(0, 0);
  }, [pathname]);

  return null;
}

export default function App() {
  return (
    <>
      <ScrollToTop />
      <Routes>
        <Route index element={<Landing />} />

        <Route element={<GuestOnly />}>
          <Route path="login" element={<Login />} />
          <Route path="register" element={<Register />} />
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
                <Route
                  path="explore"
                  element={
                    <Suspense fallback={<LoadingPanel />}>
                      <ExploreMap />
                    </Suspense>
                  }
                />
                <Route path="chatbot" element={<Chatbot />} />
                <Route path="restaurants" element={<Restaurants />} />
                <Route path="restaurants/:id" element={<RestaurantDetails />} />
                <Route path="favorites" element={<Favorites />} />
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
              <Route path="analytics" element={<AdminAnalytics />} />
              <Route path="customers" element={<Accounts key="customers" role={ROLES.customer} />} />
              <Route path="owners" element={<Accounts key="owners" role={ROLES.restaurantOwner} />} />
              <Route path="food-categories" element={<AdminFoodCategories />} />
              <Route path="activity-logs" element={<ActivityLogs />} />
              <Route path="account" element={<AdminAccount />} />
            </Route>
          </Route>
        </Route>

        <Route path="*" element={<NotFound />} />
      </Routes>
    </>
  );
}
