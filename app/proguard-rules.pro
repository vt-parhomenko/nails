# R8 for the release build (plan 1.4.9, architecture 10.22). Every library with reflection ships its own consumer
# rules, and they cover what the app does by reflection; checked on the R8 output (seeds.txt / mapping.txt):
# - kotlinx.serialization: Companion.serializer() / INSTANCE of every @Serializable class (network DTOs, DataStore
#   files, and Navigation 3 keys: NavKeySerializer finds a key's serializer by its class name on state restore);
# - Retrofit 3 (service interfaces, suspend functions, generic signatures), OkHttp, Hilt, Room 3, Tink, WorkManager
#   (workers are created by reflection), Glance (ActionCallback classes are created by reflection).
# Add app-specific rules here only for new reflection the libraries do not cover.

# Readable stack traces in crash reports (Crashlytics, Play Console): file names and line numbers stay, the mapping
# file (build/outputs/mapping/release, also packed into the AAB) restores class and method names.
-keepattributes SourceFile,LineNumberTable
-renamesourcefileattribute SourceFile
