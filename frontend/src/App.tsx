import { lazy, Suspense } from 'react';
import { Routes, Route, Navigate } from 'react-router-dom';
import { useAuth } from '@/contexts/auth-context';
import { AppShell } from '@/components/layout/app-shell';
import { LoadingSpinner } from '@/components/ui/loading-spinner';
import { ScrollToTop } from '@/components/scroll-to-top';

// Auth pages
import LoginPage from '@/pages/auth/LoginPage';
import RegisterPage from '@/pages/auth/RegisterPage';
import ForgotPasswordPage from '@/pages/auth/ForgotPasswordPage';
import ChangePasswordPage from '@/pages/auth/ChangePasswordPage';
import { ROUTES } from '@/lib/constants';

// App pages
import DashboardPage from '@/pages/DashboardPage';
import CalendarPage from '@/pages/CalendarPage';
import PurchaseOrderListPage from '@/pages/po/PurchaseOrderListPage';
import PurchaseOrderCreatePage from '@/pages/po/PurchaseOrderCreatePage';
import PurchaseOrderEditPage from '@/pages/po/PurchaseOrderEditPage';
import PurchaseOrderDetailPage from '@/pages/po/PurchaseOrderDetailPage';
import CustomerListPage from '@/pages/customers/CustomerListPage';
import CustomerDetailPage from '@/pages/customers/CustomerDetailPage';
import ProductListPage from '@/pages/products/ProductListPage';
import StockPage from '@/pages/stock/StockPage';
import ReportPage from '@/pages/reports/ReportPage';
import ProfitReportPage from '@/pages/reports/ProfitReportPage';
import SettingsPage from '@/pages/settings/SettingsPage';
import WaitlistPage from '@/pages/waitlist/WaitlistPage';
import WaitlistDisplayPage from '@/pages/waitlist/WaitlistDisplayPage';

// Admin pages
import AdminDashboardPage from '@/pages/admin/AdminDashboardPage';
import AdminUsersPage from '@/pages/admin/AdminUsersPage';
import AdminOrganizationsPage from '@/pages/admin/AdminOrganizationsPage';
import AdminSubscriptionsPage from '@/pages/admin/AdminSubscriptionsPage';
import AdminBackupPage from '@/pages/admin/AdminBackupPage';

// Public pages (lazy-loaded — standalone entry points, kept out of the main app bundle)
const CatalogPage = lazy(() => import('@/pages/catalog/CatalogPage'));
const CheckoutPage = lazy(() => import('@/pages/catalog/CheckoutPage'));
const TrackOrderPage = lazy(() => import('@/pages/catalog/TrackOrderPage'));
const OrderStatusPage = lazy(() => import('@/pages/catalog/OrderStatusPage'));
const LandingPage = lazy(() => import('@/pages/LandingPage'));

function ProtectedRoute({ children }: { children: React.ReactNode }) {
  const { isAuthenticated, isLoading, user } = useAuth();
  if (isLoading) return <div className="flex items-center justify-center min-h-screen"><LoadingSpinner size="lg" /></div>;
  if (!isAuthenticated) return <Navigate to="/login" replace />;
  // Password direset admin → wajib ganti dulu sebelum membuka halaman lain.
  if (user?.must_change_password) return <Navigate to={ROUTES.CHANGE_PASSWORD} replace />;
  return <>{children}</>;
}

function MustChangePasswordRoute({ children }: { children: React.ReactNode }) {
  const { isAuthenticated, isLoading, user } = useAuth();
  if (isLoading) return <div className="flex items-center justify-center min-h-screen"><LoadingSpinner size="lg" /></div>;
  if (!isAuthenticated) return <Navigate to="/login" replace />;
  if (!user?.must_change_password) return <Navigate to="/dashboard" replace />;
  return <>{children}</>;
}

function ModuleRoute({ module, children }: { module: string; children: React.ReactNode }) {
  const { hasModule, isLoading } = useAuth();
  if (isLoading) return <div className="flex items-center justify-center min-h-screen"><LoadingSpinner size="lg" /></div>;
  if (!hasModule(module)) return <Navigate to="/dashboard" replace />;
  return <>{children}</>;
}

function GuestRoute({ children }: { children: React.ReactNode }) {
  const { isAuthenticated, isLoading } = useAuth();
  if (isLoading) return <div className="flex items-center justify-center min-h-screen"><LoadingSpinner size="lg" /></div>;
  if (isAuthenticated) return <Navigate to="/dashboard" replace />;
  return <>{children}</>;
}

function LandingRoute() {
  const { isAuthenticated, isLoading } = useAuth();
  if (isLoading) return <div className="flex items-center justify-center min-h-screen"><LoadingSpinner size="lg" /></div>;
  if (isAuthenticated) return <Navigate to="/dashboard" replace />;
  return <LandingPage />;
}

export default function App() {
  return (
    <Suspense fallback={<div className="flex items-center justify-center min-h-screen"><LoadingSpinner size="lg" /></div>}>
    <ScrollToTop />
    <Routes>
      {/* Guest routes */}
      <Route path="/login" element={<GuestRoute><LoginPage /></GuestRoute>} />
      <Route path="/register" element={<GuestRoute><RegisterPage /></GuestRoute>} />
      <Route path="/lupa-password" element={<GuestRoute><ForgotPasswordPage /></GuestRoute>} />
      <Route path={ROUTES.CHANGE_PASSWORD} element={<MustChangePasswordRoute><ChangePasswordPage /></MustChangePasswordRoute>} />

      {/* Public routes */}
      <Route path="/" element={<LandingRoute />} />
      <Route path="/katalog/:slug" element={<CatalogPage />} />
      <Route path="/katalog/:slug/checkout" element={<CheckoutPage />} />
      <Route path="/katalog/:slug/lacak" element={<TrackOrderPage />} />
      <Route path="/katalog/:slug/pesanan/:poNumber" element={<OrderStatusPage />} />

      {/* Resto queue display — fullscreen, no app shell (for TV) */}
      <Route path="antrian/display" element={<ProtectedRoute><ModuleRoute module="resto"><WaitlistDisplayPage /></ModuleRoute></ProtectedRoute>} />

      {/* Protected routes */}
      <Route element={<ProtectedRoute><AppShell /></ProtectedRoute>}>
        <Route path="dashboard" element={<DashboardPage />} />
        <Route path="antrian" element={<ModuleRoute module="resto"><WaitlistPage /></ModuleRoute>} />
        <Route path="kalender" element={<CalendarPage />} />
        <Route path="pesanan" element={<PurchaseOrderListPage />} />
        <Route path="pesanan/baru" element={<PurchaseOrderCreatePage />} />
        <Route path="pesanan/:id/edit" element={<PurchaseOrderEditPage />} />
        <Route path="pesanan/:id" element={<PurchaseOrderDetailPage />} />
        <Route path="pelanggan" element={<CustomerListPage />} />
        <Route path="pelanggan/:id" element={<CustomerDetailPage />} />
        <Route path="produk" element={<ProductListPage />} />
        <Route path="stok" element={<StockPage />} />
        <Route path="laporan" element={<ReportPage />} />
        <Route path="laporan/laba" element={<ProfitReportPage />} />
        <Route path="pengaturan/*" element={<SettingsPage />} />

        {/* Super Admin routes */}
        <Route path="admin" element={<AdminDashboardPage />} />
        <Route path="admin/users" element={<AdminUsersPage />} />
        <Route path="admin/organizations" element={<AdminOrganizationsPage />} />
        <Route path="admin/subscriptions" element={<AdminSubscriptionsPage />} />
        <Route path="admin/backup" element={<AdminBackupPage />} />
      </Route>

      <Route path="*" element={<Navigate to="/dashboard" replace />} />
    </Routes>
    </Suspense>
  );
}
