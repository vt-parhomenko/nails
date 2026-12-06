import com.android.build.api.dsl.Lint
import org.gradle.api.Plugin
import org.gradle.api.Project
import org.gradle.api.plugins.JavaPluginExtension
import org.gradle.kotlin.dsl.configure
import org.gradle.kotlin.dsl.dependencies
import org.jetbrains.kotlin.gradle.dsl.JvmTarget
import org.jetbrains.kotlin.gradle.dsl.KotlinJvmProjectExtension
import ua.nails.buildlogic.NailsSdk
import ua.nails.buildlogic.configureDependencyLocking
import ua.nails.buildlogic.configureNailsLint
import ua.nails.buildlogic.configureUnitTests
import ua.nails.buildlogic.lib
import ua.nails.buildlogic.libs
import ua.nails.buildlogic.pluginId

/** Pure Kotlin module (no Android dependencies), checked by Android Lint as well. */
class JvmLibraryConventionPlugin : Plugin<Project> {
    override fun apply(target: Project) = with(target) {
        pluginManager.apply(libs.pluginId("kotlin-jvm"))
        pluginManager.apply(libs.pluginId("android-lint"))
        extensions.configure<JavaPluginExtension> {
            sourceCompatibility = NailsSdk.JAVA_VERSION
            targetCompatibility = NailsSdk.JAVA_VERSION
        }
        extensions.configure<KotlinJvmProjectExtension> {
            compilerOptions.jvmTarget.set(JvmTarget.JVM_17)
        }
        extensions.configure<Lint> { configureNailsLint() }
        dependencies {
            "testImplementation"(libs.lib("junit"))
        }
        configureUnitTests()
        configureDependencyLocking()
    }
}
