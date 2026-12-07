plugins {
    alias(libs.plugins.nails.android.library)
    alias(libs.plugins.nails.android.hilt)
    alias(libs.plugins.kotlin.serialization)
}

android {
    namespace = "ua.nails.core.datastore"
}

dependencies {
    implementation(libs.androidx.datastore)
    implementation(libs.tink.android)
    implementation(libs.kotlinx.serialization.json)
    implementation(libs.kotlinx.coroutines.core)
}
