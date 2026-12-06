package ua.nails.buildlogic

import com.android.build.api.dsl.CommonExtension
import com.android.build.api.dsl.Lint
import com.android.build.api.variant.ApplicationAndroidComponentsExtension
import com.android.build.api.variant.HasHostTestsBuilder
import com.android.build.api.variant.HostTestBuilder
import com.android.build.api.variant.LibraryAndroidComponentsExtension
import org.gradle.api.Project
import org.gradle.api.tasks.testing.Test
import org.gradle.kotlin.dsl.findByType
import org.gradle.kotlin.dsl.withType

/** Shared Android configuration for application and library modules. */
internal fun Project.configureKotlinAndroid(extension: CommonExtension) {
    extension.apply {
        compileSdk {
            version = release(NailsSdk.COMPILE_SDK) { minorApiLevel = NailsSdk.COMPILE_SDK_MINOR }
        }
        defaultConfig.minSdk = NailsSdk.MIN_SDK
        compileOptions.sourceCompatibility = NailsSdk.JAVA_VERSION
        compileOptions.targetCompatibility = NailsSdk.JAVA_VERSION
        testOptions.unitTests.isIncludeAndroidResources = true
        testOptions.unitTests.isReturnDefaultValues = false
        lint.configureNailsLint()
    }
    // Unit tests run for debug only, so `./gradlew test` = debug unit tests + JVM module tests.
    val disableUnitTests: (HasHostTestsBuilder) -> Unit = {
        it.hostTests[HostTestBuilder.UNIT_TEST_TYPE]?.enable = false
    }
    extensions.findByType<ApplicationAndroidComponentsExtension>()?.apply {
        beforeVariants(selector().withBuildType("release"), disableUnitTests)
    }
    extensions.findByType<LibraryAndroidComponentsExtension>()?.apply {
        beforeVariants(selector().withBuildType("release"), disableUnitTests)
    }
    configureUnitTests()
}

internal fun Lint.configureNailsLint() {
    abortOnError = true
    warningsAsErrors = true
    checkDependencies = false
    // Versions are pinned on purpose and updated by Renovate with review (architecture 2.5).
    disable += setOf("GradleDependency", "NewerVersionAvailable", "AndroidGradlePluginVersion")
}

internal fun Project.configureUnitTests() {
    tasks.withType<Test>().configureEach {
        // Keep the test JVM small: the dev machine has 8 GB RAM shared with Docker.
        maxParallelForks = 1
        maxHeapSize = "1g"
    }
}
