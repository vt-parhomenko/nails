plugins {
    alias(libs.plugins.nails.android.library)
    alias(libs.plugins.nails.android.hilt)
}

android {
    namespace = "ua.nails.core.data"
}

dependencies {
    api(project(":core:model"))
    api(project(":core:network"))
    implementation(project(":core:datastore"))
    implementation(libs.kotlinx.coroutines.core)

    testImplementation(libs.turbine)
}
