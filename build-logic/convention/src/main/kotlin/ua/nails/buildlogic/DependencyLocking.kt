package ua.nails.buildlogic

import org.gradle.api.Project

/**
 * Locks every configuration of the project. Lock files (`gradle.lockfile`) are committed.
 * Refresh: `./gradlew resolveAndLockAll --write-locks`.
 */
internal fun Project.configureDependencyLocking() {
    dependencyLocking.lockAllConfigurations()
    // Android Lint creates `*ForLint` copies of the (already locked) classpaths lazily, only when a lint task
    // is in the graph, so they cannot be written by resolveAndLockAll. They add no new dependencies.
    configurations.matching { it.name.endsWith("ForLint") }.configureEach {
        resolutionStrategy.deactivateDependencyLocking()
    }
    if (tasks.findByName("resolveAndLockAll") == null) {
        tasks.register("resolveAndLockAll") {
            notCompatibleWithConfigurationCache("Resolves configurations to write lock files")
            doFirst {
                require(gradle.startParameter.isWriteDependencyLocks) { "Run with --write-locks" }
            }
            doLast {
                configurations.filter { it.isCanBeResolved }.forEach { it.incoming.resolutionResult.root }
            }
        }
    }
}
