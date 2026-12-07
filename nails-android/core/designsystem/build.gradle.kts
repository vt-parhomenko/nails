plugins {
    alias(libs.plugins.nails.android.library)
    alias(libs.plugins.nails.android.compose)
}

android {
    namespace = "ua.nails.core.designsystem"
}

dependencies {
    // ColorSchemeName and ThemeMode: the stored choice of the color scheme (plan 1.4.12).
    api(project(":core:model"))
    api(libs.androidx.compose.material3)
    api(libs.androidx.compose.foundation)
    api(libs.androidx.compose.material.icons.core)
}
