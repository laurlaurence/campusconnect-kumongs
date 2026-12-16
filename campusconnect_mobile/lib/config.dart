import 'package:flutter/foundation.dart';

// lib/config.dart — environment-based and platform-aware configuration
class AppConfig {
  static const String _envUrl = String.fromEnvironment("BASE_URL");

  static bool _isLocalhost(String url) {
    final lower = url.toLowerCase();
    return lower.contains('localhost') ||
        lower.contains('127.0.0.1') ||
        lower.contains('0.0.0.0');
  }

  static String get baseUrl {
    if (_envUrl.isNotEmpty) {
      if (kReleaseMode && _isLocalhost(_envUrl)) {
        throw StateError(
          'Release builds cannot use a localhost BASE_URL. '
          'Pass --dart-define=BASE_URL=https://your-api.example/api/v1',
        );
      }
      return _envUrl;
    }

    // Production / release web builds must receive BASE_URL from Vercel.
    if (kReleaseMode) {
      throw StateError(
        'BASE_URL is required for release builds. '
        'Set the Vercel environment variable BASE_URL to your Render API '
        '(including /api/v1).',
      );
    }

    // Android emulator requires 10.0.2.2 to access host machine
    if (!kIsWeb && defaultTargetPlatform == TargetPlatform.android) {
      return "http://10.0.2.2:8000/api/v1";
    }
    // Windows desktop, web browser, macOS, Linux use localhost (debug only)
    return "http://127.0.0.1:8000/api/v1";
  }
}
