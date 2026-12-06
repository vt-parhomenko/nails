plugins {
    alias(libs.plugins.nails.android.library)
    alias(libs.plugins.nails.android.compose)
}

android {
    namespace = "ua.nails.core.designsystem"
}

dependencies {
    api(libs.androidx.compose.material3)
    api(libs.androidx.compose.foundation)
    api(libs.androidx.compose.material.icons.core)
}
