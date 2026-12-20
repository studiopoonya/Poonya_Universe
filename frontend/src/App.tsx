import { BrowserRouter, Routes, Route, Navigate } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { Toaster } from 'react-hot-toast'
import { lazy, Suspense } from 'react'
import PublicLayout from '@/layouts/PublicLayout'
import HomePage       from '@/pages/HomePage'
import PageFallback   from '@/components/ui/PageFallback'

// Everything except the landing page loads on demand, so a customer's first visit doesn't
// download the whole admin panel (charts, tables, QR/2FA) along with it.
const BookingPage        = lazy(() => import('@/pages/BookingPage'))
const BookingSuccessPage = lazy(() => import('@/pages/BookingSuccessPage'))
const CheckBookingPage   = lazy(() => import('@/pages/CheckBookingPage'))
const LoginPage      = lazy(() => import('@/pages/LoginPage'))
const AdminLayout    = lazy(() => import('@/layouts/AdminLayout'))
const AdminDashboard = lazy(() => import('@/pages/admin/AdminDashboard'))
const AdminStudios   = lazy(() => import('@/pages/admin/AdminStudios'))
const AdminBookings  = lazy(() => import('@/pages/admin/AdminBookings'))
const AdminSettings  = lazy(() => import('@/pages/admin/AdminSettings'))
const AdminAccounts  = lazy(() => import('@/pages/admin/AdminAccounts'))
const AdminEmail     = lazy(() => import('@/pages/admin/AdminEmail'))
const AdminPromos    = lazy(() => import('@/pages/admin/AdminPromos'))
const AdminSchedule  = lazy(() => import('@/pages/admin/AdminSchedule'))
const AdminSecurity  = lazy(() => import('@/pages/admin/AdminSecurity'))
const AdminAddons    = lazy(() => import('@/pages/admin/AdminAddons'))
const AdminManualQris = lazy(() => import('@/pages/admin/AdminManualQris'))
const AdminManualQrisCode = lazy(() => import('@/pages/admin/AdminManualQrisCode'))
const AdminTransactions = lazy(() => import('@/pages/admin/AdminTransactions'))
const AdminReview    = lazy(() => import('@/pages/admin/AdminReview'))
const AdminAttendance = lazy(() => import('@/pages/admin/AdminAttendance'))
const AttendanceKioskPage = lazy(() => import('@/pages/AttendanceKioskPage'))
const AdminReports   = lazy(() => import('@/pages/admin/AdminReports'))
const AdminActivity  = lazy(() => import('@/pages/admin/AdminActivity'))
const AdminBackup    = lazy(() => import('@/pages/admin/AdminBackup'))

const queryClient = new QueryClient({
  defaultOptions: {
    queries: {
      retry: 1,
      refetchOnWindowFocus: false,
    },
  },
})

function RequireAdmin({ children }: { children: React.ReactNode }) {
  const token = localStorage.getItem('token')
  if (!token) return <Navigate to="/admin/login" replace />
  return <>{children}</>
}

export default function App() {
  return (
    <QueryClientProvider client={queryClient}>
      <BrowserRouter>
        <Suspense fallback={<PageFallback />}>
        <Routes>
          {/* Public */}
          <Route element={<PublicLayout />}>
            <Route path="/"        element={<HomePage />} />
            <Route path="/booking" element={<BookingPage />} />
            <Route path="/booking/success" element={<BookingSuccessPage />} />
            <Route path="/cek-booking" element={<CheckBookingPage />} />
          </Route>

          {/* Admin login (no auth required) */}
          <Route path="/admin/login" element={<LoginPage />} />

          {/* Clock-in page on the studio tablet: needs a registered tablet, not a login */}
          <Route path="/absen" element={<AttendanceKioskPage />} />

          {/* Code shown to customers: signed in, but without the admin menu around it */}
          <Route path="/admin/qris/:orderId" element={<RequireAdmin><AdminManualQrisCode /></RequireAdmin>} />

          {/* Admin (auth required) */}
          <Route
            path="/admin"
            element={
              <RequireAdmin>
                <AdminLayout />
              </RequireAdmin>
            }
          >
            <Route index                element={<AdminDashboard />} />
            <Route path="bookings"      element={<AdminBookings />} />
            <Route path="studios"       element={<AdminStudios />} />
            <Route path="settings"      element={<AdminSettings />} />
            <Route path="accounts"      element={<AdminAccounts />} />
            <Route path="email"         element={<AdminEmail />} />
            <Route path="promos"        element={<AdminPromos />} />
            <Route path="schedule"      element={<AdminSchedule />} />
            <Route path="security"      element={<AdminSecurity />} />
            <Route path="addons"        element={<AdminAddons />} />
            <Route path="qris"          element={<AdminManualQris />} />
            <Route path="transactions"  element={<AdminTransactions />} />
            <Route path="reports"       element={<AdminReports />} />
            <Route path="review"        element={<AdminReview />} />
            <Route path="attendance"    element={<AdminAttendance />} />
            <Route path="logs"          element={<AdminActivity />} />
            <Route path="backup"        element={<AdminBackup />} />
          </Route>

          <Route path="*" element={<Navigate to="/" replace />} />
        </Routes>
        </Suspense>
      </BrowserRouter>
      <Toaster
        position="top-center"
        toastOptions={{
          style: {
            borderRadius: '12px',
            background: '#fff',
            color: '#1f2937',
            fontSize: '14px',
            boxShadow: '0 4px 16px rgba(0,0,0,0.08)',
          },
        }}
      />
    </QueryClientProvider>
  )
}
