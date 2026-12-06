package ua.nails.core.data

/** Human-readable device name for `device_name` in POST /auth/token, e.g. "Google Pixel 8". */
data class DeviceInfo(val name: String)

/** This build, as the user sees it in "Ще" and as `X-App-Version` sends it ([versionCode]). */
data class AppInfo(val versionName: String, val versionCode: Int)
