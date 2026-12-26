import {
  PlusJakartaSans_400Regular,
  PlusJakartaSans_500Medium,
  PlusJakartaSans_600SemiBold,
  PlusJakartaSans_700Bold,
  PlusJakartaSans_800ExtraBold,
  useFonts,
} from '@expo-google-fonts/plus-jakarta-sans';
import { QueryClientProvider } from '@tanstack/react-query';
import { DarkTheme, DefaultTheme, SplashScreen, Stack, ThemeProvider } from 'expo-router';
import { StatusBar } from 'expo-status-bar';
import { useEffect, useMemo } from 'react';
import { View } from 'react-native';

import { StackHeader } from '@/components/navigation';
import { OfflineBanner } from '@/components/OfflineBanner';
import { REQUEST_KIND_LABEL } from '@/components/RequestRow';
import { LoadingView } from '@/components/ui';
import { usePushNotifications } from '@/hooks/usePushNotifications';
import { initPush } from '@/lib/onesignal';
import { initSentry, setSentryUser, wrapRoot } from '@/lib/sentry';
import { queryClient } from '@/lib/queryClient';
import { useSession } from '@/lib/session';
import { useAppearance, useTheme } from '@/theme';

void SplashScreen.preventAutoHideAsync();

// Sentry first, so it also catches errors while the rest starts up.
initSentry();
// OneSignal starts once with the app; permission is asked later, after sign-in.
initPush();

function RootLayout() {
  const status = useSession((state) => state.status);
  const hydrate = useSession((state) => state.hydrate);
  const hydrateAppearance = useAppearance((state) => state.hydrate);
  const { colors, dark } = useTheme();
  const [fontsLoaded, fontError] = useFonts({
    PlusJakartaSans_400Regular,
    PlusJakartaSans_500Medium,
    PlusJakartaSans_600SemiBold,
    PlusJakartaSans_700Bold,
    PlusJakartaSans_800ExtraBold,
  });

  usePushNotifications();

  const userId = useSession((state) => state.user?.id ?? null);
  useEffect(() => {
    setSentryUser(userId);
  }, [userId]);

  useEffect(() => {
    void hydrate();
    void hydrateAppearance();
  }, [hydrate, hydrateAppearance]);

  useEffect(() => {
    if (status === 'signedOut') {
      queryClient.clear();
    }
  }, [status]);

  const ready = status !== 'loading' && (fontsLoaded || Boolean(fontError));

  useEffect(() => {
    if (ready) {
      void SplashScreen.hideAsync();
    }
  }, [ready]);

  const navigationTheme = useMemo(() => {
    const base = dark ? DarkTheme : DefaultTheme;
    return {
      ...base,
      colors: {
        ...base.colors,
        primary: colors.primary,
        background: colors.background,
        card: colors.background,
        text: colors.text,
        border: colors.separator,
        notification: colors.primary,
      },
    };
  }, [colors, dark]);

  if (!ready) {
    return (
      <View style={{ flex: 1, backgroundColor: colors.background }}>
        <LoadingView />
      </View>
    );
  }

  const signedIn = status === 'signedIn';

  return (
    <QueryClientProvider client={queryClient}>
      <ThemeProvider value={navigationTheme}>
        <StatusBar style={dark ? 'light' : 'dark'} />
        <OfflineBanner>
          <Stack
            screenOptions={{
              header: ({ options, back }) => <StackHeader title={options.title} canGoBack={Boolean(back)} right={options.headerRight?.({ canGoBack: Boolean(back) })} />,
              contentStyle: { backgroundColor: colors.background },
            }}>
            <Stack.Protected guard={!signedIn}>
              <Stack.Screen name="login" options={{ headerShown: false }} />
              <Stack.Screen name="email-login" options={{ headerShown: false, animation: 'fade' }} />
            </Stack.Protected>

            <Stack.Protected guard={signedIn}>
              <Stack.Screen name="(app)" options={{ headerShown: false }} />
              <Stack.Screen
                name="attendance/check"
                options={{
                  presentation: 'fullScreenModal',
                  gestureEnabled: false,
                  headerShown: false,
                }}
              />
              <Stack.Screen name="attendance/master-face" options={{ title: 'Foto Profil' }} />
              <Stack.Screen name="attendance/[id]" options={{ title: 'Detail Presensi' }} />
              <Stack.Screen name="calendar" options={{ title: 'Kalender Cuti Tim' }} />
              <Stack.Screen name="request/leave/new" options={{ title: `Ajukan ${REQUEST_KIND_LABEL.leave}` }} />
              <Stack.Screen name="request/overtime/new" options={{ title: 'Ajukan Lembur' }} />
              <Stack.Screen name="request/correction/new" options={{ title: 'Ajukan Koreksi Absensi' }} />
              <Stack.Screen name="request/resignation/new" options={{ title: 'Pengunduran Diri' }} />
              <Stack.Screen name="request/shift-swap/index" options={{ title: 'Tukar Shift' }} />
              <Stack.Screen name="request/shift-swap/new" options={{ title: 'Ajukan Tukar Shift' }} />
              <Stack.Screen name="approval/shift-swap/[id]" options={{ title: 'Persetujuan Tukar Shift' }} />
              <Stack.Screen name="request/[type]/[id]" options={{ title: 'Detail Pengajuan' }} />
              <Stack.Screen name="approval/[type]/[id]" options={{ title: 'Proses Persetujuan' }} />
              <Stack.Screen name="team/assign" options={{ title: 'Jadwalkan Pekerja' }} />
              <Stack.Screen name="team/freelancer/new" options={{ title: 'Tambah Freelancer' }} />
              <Stack.Screen name="settings/appearance" options={{ title: 'Tampilan' }} />
              <Stack.Screen name="client/index" options={{ title: 'PIC' }} />
              <Stack.Screen name="client/company/new" options={{ title: 'Tambah Badan Usaha' }} />
              <Stack.Screen name="client/company/[id]" options={{ title: 'Badan Usaha' }} />
              <Stack.Screen name="client/company/[id]/edit" options={{ title: 'Ubah Data Badan Usaha' }} />
              <Stack.Screen name="client/company/[id]/policy" options={{ title: 'Kebijakan Absensi' }} />
              <Stack.Screen name="client/company/[id]/locations" options={{ title: 'Lokasi Absensi' }} />
              <Stack.Screen name="client/company/[id]/location" options={{ title: 'Lokasi Absensi' }} />
              <Stack.Screen name="client/company/[id]/divisions" options={{ title: 'Divisi' }} />
              <Stack.Screen name="client/company/[id]/division" options={{ title: 'Divisi' }} />
              <Stack.Screen name="client/accounts" options={{ title: 'Akun & Akses' }} />
              <Stack.Screen name="client/account/new" options={{ title: 'Tambah Akun' }} />
              <Stack.Screen name="client/account/[id]" options={{ title: 'Ubah Akun' }} />
            </Stack.Protected>

          </Stack>
        </OfflineBanner>
      </ThemeProvider>
    </QueryClientProvider>
  );
}

export default wrapRoot(RootLayout);
