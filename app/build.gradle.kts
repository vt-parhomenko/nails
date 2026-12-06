plugins {
    alias(libs.plugins.nails.android.application)
    alias(libs.plugins.nails.android.compose)
    alias(libs.plugins.nails.android.hilt)
    alias(libs.plugins.kotlin.serialization)
}

// Temporary identity and API URLs live in gradle.properties (one place, see the comment there).
fun prop(name: String): String = providers.gradleProperty(name).get()
fun quoted(value: String) = "\"" + value.replace("\\", "\\\\").replace("\"", "\\\"") + "\""

android {
    namespace = "ua.nails.app"

    defaultConfig {
        applicationId = prop("nails.applicationId")
        versionCode = prop("nails.versionCode").toInt()
        versionName = prop("nails.versionName")
        resValue("string", "app_name", prop("nails.appName"))
    }

    buildTypes {
        debug {
            applicationIdSuffix = ".debug"
            versionNameSuffix = "-debug"
            buildConfigField("String", "API_BASE_URL", quoted(prop("nails.apiBaseUrl.debug")))
        }
        release {
            isMinifyEnabled = true
            isShrinkResources = true
            proguardFiles(getDefaultProguardFile("proguard-android-optimize.txt"), "proguard-rules.pro")
            buildConfigField("String", "API_BASE_URL", quoted(prop("nails.apiBaseUrl.release")))
        }
    }

    buildFeatures {
        buildConfig = true
        resValues = true
    }
}

dependencies {
    implementation(project(":core:model"))
    implementation(project(":core:network"))
    implementation(project(":core:data"))
    implementation(project(":core:datastore"))
    implementation(project(":core:designsystem"))
    implementation(project(":feature:auth"))
    implementation(project(":feature:schedule"))

    implementation(libs.androidx.core.ktx)
    implementation(libs.androidx.activity.compose)
    implementation(libs.androidx.lifecycle.runtime.compose)
    implementation(libs.androidx.lifecycle.viewmodel.compose)
    implementation(libs.androidx.lifecycle.viewmodel.navigation3)
    implementation(libs.androidx.navigation3.runtime)
    implementation(libs.androidx.navigation3.ui)
    implementation(libs.androidx.hilt.lifecycle.viewmodel.compose)
    implementation(libs.kotlinx.serialization.json)

    // App launch smoke test on Robolectric with the real Hilt graph.
    testImplementation(libs.junit)
    testImplementation(libs.robolectric)
    testImplementation(libs.androidx.test.core)
    testImplementation(libs.hilt.android.testing)
    testImplementation(platform(libs.androidx.compose.bom))
    testImplementation(libs.androidx.compose.ui.test.junit4)
    kspTest(libs.hilt.compiler)
    kspTest(libs.kotlin.metadata.jvm)
}
