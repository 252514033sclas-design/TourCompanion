import { lazy, Suspense } from 'react'
import { Navigate, Route, Routes } from 'react-router-dom'
import { Skeleton } from '../components/ui'
import AppLayout from '../layouts/AppLayout'
import ProtectedRoute from './ProtectedRoute'

const LoginPage = lazy(() => import('../pages/LoginPage'))
const RegisterPage = lazy(() => import('../pages/RegisterPage'))
const DashboardPage = lazy(() => import('../pages/DashboardPage'))
const ChatPage = lazy(() => import('../pages/ChatPage'))
const ExplorePage = lazy(() => import('../pages/ExplorePage'))
const TravelTipsPage = lazy(() => import('../pages/TravelTipsPage'))
const PackingPage = lazy(() => import('../pages/PackingPage'))
const SafetyPage = lazy(() => import('../pages/SafetyPage'))
const EmergencyPage = lazy(() => import('../pages/EmergencyPage'))
const ProfilePage = lazy(() => import('../pages/ProfilePage'))
const SettingsPage = lazy(() => import('../pages/SettingsPage'))
const DataSourcesPage = lazy(() => import('../pages/DataSourcesPage'))

function PageFallback() {
  return (
    <div className="space-y-4 py-4">
      <Skeleton className="h-8 w-48" />
      <Skeleton className="h-36 w-full rounded-2xl" />
      <Skeleton className="h-36 w-full rounded-2xl" />
    </div>
  )
}

export default function AppRoutes() {
  return (
    <Suspense fallback={<PageFallback />}>
      <Routes>
        <Route path="/login" element={<LoginPage />} />
        <Route path="/register" element={<RegisterPage />} />

        <Route element={<ProtectedRoute />}>
          <Route element={<AppLayout />}>
            <Route path="/" element={<DashboardPage />} />
            <Route path="/chat" element={<ChatPage />} />
            <Route path="/explore" element={<ExplorePage />} />
            <Route path="/tips" element={<TravelTipsPage />} />
            <Route path="/packing" element={<PackingPage />} />
            <Route path="/safety" element={<SafetyPage />} />
            <Route path="/emergency" element={<EmergencyPage />} />
            <Route path="/profile" element={<ProfilePage />} />
            <Route path="/settings" element={<SettingsPage />} />
            <Route path="/data-sources" element={<DataSourcesPage />} />
          </Route>
        </Route>

        <Route path="*" element={<Navigate to="/" replace />} />
      </Routes>
    </Suspense>
  )
}
