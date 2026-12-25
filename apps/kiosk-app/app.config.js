// SIG Kiosk app configuration (Expo). Built by scripts/build-kiosk-apk.sh.
// KIOSK_ALLOW_HTTP=1 permits plain-HTTP servers, for testing against a laptop on the local
// network (for example http://10.0.2.2:9082 from the Android emulator). Never for production:
// the terminal token would cross the network unencrypted.
const allowHttp = process.env.KIOSK_ALLOW_HTTP === '1';

module.exports = {
  expo: {
    name: 'SIG Workforce Kiosk',
    slug: 'sig-kiosk',
    version: '0.2.1',
    orientation: 'landscape',
    icon: './assets/icon.png',
    userInterfaceStyle: 'light',
    backgroundColor: '#f4f6f9',
    splash: { image: './assets/splash-icon.png', resizeMode: 'contain', backgroundColor: '#ffffff' },
    android: {
      package: 'sb.gov.sig.kiosk',
      versionCode: 4,
      permissions: ['android.permission.CAMERA'],
      // Added by library defaults but not used: no audio, no shared storage, no overlay
      // window, no biometric unlock of the secure store, no vibration.
      blockedPermissions: [
        'android.permission.RECORD_AUDIO',
        'android.permission.READ_EXTERNAL_STORAGE',
        'android.permission.WRITE_EXTERNAL_STORAGE',
        'android.permission.SYSTEM_ALERT_WINDOW',
        'android.permission.USE_BIOMETRIC',
        'android.permission.USE_FINGERPRINT',
        'android.permission.VIBRATE',
      ],
      predictiveBackGestureEnabled: false,
    },
    plugins: [
      ['expo-camera', { cameraPermission: 'The kiosk uses the camera to read QR cards and take a photo when you clock in.', recordAudioAndroid: false }],
      'expo-sqlite',
      'expo-secure-store',
      ['expo-build-properties', { android: { usesCleartextTraffic: allowHttp } }],
    ],
  },
};
