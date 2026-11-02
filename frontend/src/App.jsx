import { useEffect } from 'react';
import { Route, Routes, useLocation } from 'react-router';
import CustomerLayout from './components/layout/CustomerLayout';
import OwnerLayout from './components/layout/OwnerLayout';
import { ROLES } from './lib/roles';
import Login from './pages/auth/Login';
import Register from './pages/auth/Register';
import Chatbot from './pages/customer/Chatbot';
import Discover from './pages/customer/Discover';
import RestaurantDetails from './pages/customer/RestaurantDetails';
import Landing from './pages/Landing';
import NotFound from './pages/NotFound';
import Dashboard from './pages/owner/Dashboard';
import Insights from './pages/owner/Insights';
import { GuestOnly, RequireRole } from './routes/guards';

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
        </Route>

        <Route element={<RequireRole role={ROLES.customer} />}>
          <Route element={<CustomerLayout />}>
            <Route path="discover" element={<Discover />} />
            <Route path="chatbot" element={<Chatbot />} />
            <Route path="restaurants/:id" element={<RestaurantDetails />} />
          </Route>
        </Route>

        <Route path="owner" element={<RequireRole role={ROLES.restaurantStaff} />}>
          <Route element={<OwnerLayout />}>
            <Route path="dashboard" element={<Dashboard />} />
            <Route path="insights" element={<Insights />} />
          </Route>
        </Route>

        <Route path="*" element={<NotFound />} />
      </Routes>
    </>
  );
}
