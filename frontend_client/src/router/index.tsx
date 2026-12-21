import { lazy, Suspense } from 'react';
import { createBrowserRouter, Navigate } from 'react-router-dom';
import PublicLayout from '@/layouts/PublicLayout';
import AccountLayout from '@/layouts/AccountLayout';
import { ProtectedRoute, GuestRoute } from './guards';
import { FullPageSpinner } from '@/components/ui/Spinner';
import { CERTIFICATES_ONLY, LEARNER_SPACE_ONLY } from '@/config';

const LoginPage = lazy(() => import('@/pages/public/LoginPage'));
const RegisterPage = lazy(() => import('@/pages/public/RegisterPage'));
const ForgotPasswordPage = lazy(() => import('@/pages/public/ForgotPasswordPage'));
const ResetPasswordPage = lazy(() => import('@/pages/public/ResetPasswordPage'));
const CertificateVerificationPage = lazy(() => import('@/pages/public/CertificateVerificationPage'));

const DashboardPage = lazy(() => import('@/pages/account/DashboardPage'));
const OrdersPage = lazy(() => import('@/pages/account/OrdersPage'));
const InvoicesPage = lazy(() => import('@/pages/account/InvoicesPage'));
const FormationsPage = lazy(() => import('@/pages/account/FormationsPage'));
const LearnerPage = lazy(() => import('@/pages/account/LearnerPage'));
const SessionsPage = lazy(() => import('@/pages/account/SessionsPage'));
const ExamsPage = lazy(() => import('@/pages/account/ExamsPage'));
const ProfilePage = lazy(() => import('@/pages/account/ProfilePage'));
const PrestationsPage = lazy(() => import('@/pages/account/PrestationsPage'));
const NotificationsPage = lazy(() => import('@/pages/account/NotificationsPage'));

const SuspenseWrapper = ({ children }: { children: React.ReactNode }) => (
  <Suspense fallback={<FullPageSpinner />}>{children}</Suspense>
);

const accountChildren = () => [
  { index: true, element: <SuspenseWrapper><DashboardPage /></SuspenseWrapper> },
  { path: 'commandes', element: <SuspenseWrapper><OrdersPage /></SuspenseWrapper> },
  { path: 'factures', element: <SuspenseWrapper><InvoicesPage /></SuspenseWrapper> },
  { path: 'formations', element: <SuspenseWrapper><FormationsPage /></SuspenseWrapper> },
  { path: 'fiche-apprenant', element: <SuspenseWrapper><LearnerPage /></SuspenseWrapper> },
  { path: 'sessions', element: <SuspenseWrapper><SessionsPage /></SuspenseWrapper> },
  { path: 'examens', element: <SuspenseWrapper><ExamsPage /></SuspenseWrapper> },
  { path: 'profil', element: <SuspenseWrapper><ProfilePage /></SuspenseWrapper> },
  { path: 'prestations', element: <SuspenseWrapper><PrestationsPage /></SuspenseWrapper> },
  { path: 'notifications', element: <SuspenseWrapper><NotificationsPage /></SuspenseWrapper> },
];

// Site réduit à la vérification des certificats (voir src/config.ts) : toute
// autre adresse renvoie vers la recherche de certificat.
const certificatesOnlyRoutes = [
  {
    path: '/',
    element: <PublicLayout />,
    children: [
      { index: true, element: <Navigate to="/verifier-certificat" replace /> },
      { path: 'verifier-certificat', element: <SuspenseWrapper><CertificateVerificationPage /></SuspenseWrapper> },
      // Cible du QR code imprime sur chaque certificat.
      { path: 'verifier-certificat/:number', element: <SuspenseWrapper><CertificateVerificationPage /></SuspenseWrapper> },
    ],
  },
  { path: '*', element: <Navigate to="/verifier-certificat" replace /> },
];

// Espace apprenant : connexion, inscription, mot de passe oublié, compte et
// vérification de certificat. Catalogue, panier et paiement restent masqués.
const learnerSpaceRoutes = () => [
  {
    path: '/',
    element: <PublicLayout />,
    children: [
      { index: true, element: <Navigate to="/connexion" replace /> },
      { path: 'connexion', element: <GuestRoute><SuspenseWrapper><LoginPage /></SuspenseWrapper></GuestRoute> },
      { path: 'inscription', element: <GuestRoute><SuspenseWrapper><RegisterPage /></SuspenseWrapper></GuestRoute> },
      { path: 'mot-de-passe-oublie', element: <GuestRoute><SuspenseWrapper><ForgotPasswordPage /></SuspenseWrapper></GuestRoute> },
      { path: 'reset-password', element: <GuestRoute><SuspenseWrapper><ResetPasswordPage /></SuspenseWrapper></GuestRoute> },
      { path: 'verifier-certificat', element: <SuspenseWrapper><CertificateVerificationPage /></SuspenseWrapper> },
      // Cible du QR code imprime sur chaque certificat.
      { path: 'verifier-certificat/:number', element: <SuspenseWrapper><CertificateVerificationPage /></SuspenseWrapper> },
    ],
  },
  {
    path: '/mon-compte',
    element: <ProtectedRoute><AccountLayout /></ProtectedRoute>,
    children: accountChildren(),
  },
  { path: '*', element: <Navigate to="/connexion" replace /> },
];

const fullSiteRoutes = () => {
  const HomePage = lazy(() => import('@/pages/public/HomePage'));
  const ProductDetailPage = lazy(() => import('@/pages/public/ProductDetailPage'));
  const PackageDetailPage = lazy(() => import('@/pages/public/PackageDetailPage'));
  const CartPage = lazy(() => import('@/pages/public/CartPage'));
  const PaymentPage = lazy(() => import('@/pages/public/PaymentPage'));

  return [
    {
      path: '/',
      element: <PublicLayout />,
      children: [
        { index: true, element: <SuspenseWrapper><HomePage /></SuspenseWrapper> },
        { path: 'catalogue', element: <Navigate to="/" replace /> },
        { path: 'produits/:slug', element: <SuspenseWrapper><ProductDetailPage /></SuspenseWrapper> },
        { path: 'packages/:id', element: <SuspenseWrapper><PackageDetailPage /></SuspenseWrapper> },
        { path: 'panier', element: <SuspenseWrapper><CartPage /></SuspenseWrapper> },
        { path: 'paiement/:orderId', element: <SuspenseWrapper><PaymentPage /></SuspenseWrapper> },
        { path: 'connexion', element: <GuestRoute><SuspenseWrapper><LoginPage /></SuspenseWrapper></GuestRoute> },
        { path: 'inscription', element: <GuestRoute><SuspenseWrapper><RegisterPage /></SuspenseWrapper></GuestRoute> },
        { path: 'mot-de-passe-oublie', element: <GuestRoute><SuspenseWrapper><ForgotPasswordPage /></SuspenseWrapper></GuestRoute> },
        { path: 'reset-password', element: <GuestRoute><SuspenseWrapper><ResetPasswordPage /></SuspenseWrapper></GuestRoute> },
        { path: 'verifier-certificat', element: <SuspenseWrapper><CertificateVerificationPage /></SuspenseWrapper> },
        // Cible du QR code imprime sur chaque certificat.
        { path: 'verifier-certificat/:number', element: <SuspenseWrapper><CertificateVerificationPage /></SuspenseWrapper> },
      ],
    },
    {
      path: '/mon-compte',
      element: <ProtectedRoute><AccountLayout /></ProtectedRoute>,
      children: accountChildren(),
    },
    { path: '*', element: <SuspenseWrapper><HomePage /></SuspenseWrapper> },
  ];
};

export const router = createBrowserRouter(
  CERTIFICATES_ONLY ? certificatesOnlyRoutes : LEARNER_SPACE_ONLY ? learnerSpaceRoutes() : fullSiteRoutes(),
);
