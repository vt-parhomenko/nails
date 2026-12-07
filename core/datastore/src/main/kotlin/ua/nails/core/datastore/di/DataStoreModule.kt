package ua.nails.core.datastore.di

import android.content.Context
import androidx.datastore.core.DataStore
import androidx.datastore.core.DataStoreFactory
import androidx.datastore.core.handlers.ReplaceFileCorruptionHandler
import androidx.datastore.dataStoreFile
import com.google.crypto.tink.Aead
import com.google.crypto.tink.KeyTemplates
import com.google.crypto.tink.RegistryConfiguration
import com.google.crypto.tink.aead.AeadConfig
import com.google.crypto.tink.integration.android.AndroidKeysetManager
import dagger.Binds
import dagger.Module
import dagger.Provides
import dagger.hilt.InstallIn
import dagger.hilt.android.qualifiers.ApplicationContext
import dagger.hilt.components.SingletonComponent
import javax.inject.Singleton
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.SupervisorJob
import ua.nails.core.datastore.AgentConversationStore
import ua.nails.core.datastore.AppearanceStore
import ua.nails.core.datastore.DataStoreAgentConversationStore
import ua.nails.core.datastore.StoredAgentConversation
import ua.nails.core.datastore.CalendarSlotsStore
import ua.nails.core.datastore.DataStoreCalendarSlotsStore
import ua.nails.core.datastore.DataStoreAppearanceStore
import ua.nails.core.datastore.DataStoreShareLinksStore
import ua.nails.core.datastore.EncryptedSessionStore
import ua.nails.core.datastore.EncryptedStateSerializer
import ua.nails.core.datastore.JsonSerializer
import ua.nails.core.datastore.SessionStore
import ua.nails.core.datastore.ShareLinksStore
import ua.nails.core.datastore.StoredAppearance
import ua.nails.core.datastore.StoredShareState
import ua.nails.core.datastore.StoredSlotsState
import ua.nails.core.datastore.StoredState
import ua.nails.core.datastore.StoredVoicePreferences
import ua.nails.core.datastore.DataStoreVoicePreferencesStore
import ua.nails.core.datastore.VoicePreferencesStore
import ua.nails.core.datastore.DataStoreSchedulePreferencesStore
import ua.nails.core.datastore.SchedulePreferencesStore
import ua.nails.core.datastore.StoredSchedulePreferences

@Module
@InstallIn(SingletonComponent::class)
internal object DataStoreModule {
    private const val KEYSET_NAME = "nails_session_keyset"
    private const val KEYSET_PREFS = "nails_crypto"
    private const val MASTER_KEY_URI = "android-keystore://nails_session_master_key"

    @Provides
    @Singleton
    fun sessionDataStore(@ApplicationContext context: Context): DataStore<StoredState> =
        DataStoreFactory.create(
            serializer = EncryptedStateSerializer { keystoreAead(context) },
            corruptionHandler = ReplaceFileCorruptionHandler { StoredState() },
            scope = CoroutineScope(Dispatchers.IO + SupervisorJob()),
            produceFile = { context.dataStoreFile("session.bin") },
        )

    /** Device settings (plan 1.4.12): plain JSON, nothing secret in it. */
    @Provides
    @Singleton
    fun appearanceDataStore(@ApplicationContext context: Context): DataStore<StoredAppearance> =
        DataStoreFactory.create(
            serializer = JsonSerializer(StoredAppearance.serializer(), StoredAppearance()),
            corruptionHandler = ReplaceFileCorruptionHandler { StoredAppearance() },
            scope = CoroutineScope(Dispatchers.IO + SupervisorJob()),
            produceFile = { context.dataStoreFile("appearance.json") },
        )

    /** The last links of «Поділитись» (plan 1.4.10): public links, plain JSON; cleared with the account's data. */
    @Provides
    @Singleton
    fun shareDataStore(@ApplicationContext context: Context): DataStore<StoredShareState> =
        DataStoreFactory.create(
            serializer = JsonSerializer(StoredShareState.serializer(), StoredShareState()),
            corruptionHandler = ReplaceFileCorruptionHandler { StoredShareState() },
            scope = CoroutineScope(Dispatchers.IO + SupervisorJob()),
            produceFile = { context.dataStoreFile("share.json") },
        )

    /** Voice settings of the device (plan 1.4.5): plain JSON, kept on sign-out like the appearance. */
    @Provides
    @Singleton
    fun voiceDataStore(@ApplicationContext context: Context): DataStore<StoredVoicePreferences> =
        DataStoreFactory.create(
            serializer = JsonSerializer(StoredVoicePreferences.serializer(), StoredVoicePreferences()),
            corruptionHandler = ReplaceFileCorruptionHandler { StoredVoicePreferences() },
            scope = CoroutineScope(Dispatchers.IO + SupervisorJob()),
            produceFile = { context.dataStoreFile("voice.json") },
        )

    /** How the day screen shows a day (plan 1.4.13): plain JSON, kept on sign-out like the appearance. */
    @Provides
    @Singleton
    fun scheduleDataStore(@ApplicationContext context: Context): DataStore<StoredSchedulePreferences> =
        DataStoreFactory.create(
            serializer = JsonSerializer(StoredSchedulePreferences.serializer(), StoredSchedulePreferences()),
            corruptionHandler = ReplaceFileCorruptionHandler { StoredSchedulePreferences() },
            scope = CoroutineScope(Dispatchers.IO + SupervisorJob()),
            produceFile = { context.dataStoreFile("schedule.json") },
        )

    /**
     * The last GET /calendar/slots of the reference services for the widget's strip of the day (plan 1.4.13): free
     * times only, plain JSON; cleared with the account's data.
     */
    @Provides
    @Singleton
    fun calendarSlotsDataStore(@ApplicationContext context: Context): DataStore<StoredSlotsState> =
        DataStoreFactory.create(
            serializer = JsonSerializer(StoredSlotsState.serializer(), StoredSlotsState()),
            corruptionHandler = ReplaceFileCorruptionHandler { StoredSlotsState() },
            scope = CoroutineScope(Dispatchers.IO + SupervisorJob()),
            produceFile = { context.dataStoreFile("calendar_slots.json") },
        )

    /**
     * The assistant's conversation (plan 1.6.2): command ids and typed texts for the last minutes, so a result survives
     * Android closing the app; plain JSON in the app's files (not in backups); cleared with the account's data.
     */
    @Provides
    @Singleton
    fun agentDataStore(@ApplicationContext context: Context): DataStore<StoredAgentConversation> =
        DataStoreFactory.create(
            serializer = JsonSerializer(StoredAgentConversation.serializer(), StoredAgentConversation()),
            corruptionHandler = ReplaceFileCorruptionHandler { StoredAgentConversation() },
            scope = CoroutineScope(Dispatchers.IO + SupervisorJob()),
            produceFile = { context.dataStoreFile("agent.json") },
        )

    /** Tink AEAD whose keyset is wrapped by a key in Android Keystore (architecture 10.9). */
    private fun keystoreAead(context: Context): Aead {
        AeadConfig.register()
        return AndroidKeysetManager.Builder()
            .withSharedPref(context, KEYSET_NAME, KEYSET_PREFS)
            .withKeyTemplate(KeyTemplates.get("AES256_GCM"))
            .withMasterKeyUri(MASTER_KEY_URI)
            .build()
            .keysetHandle
            .getPrimitive(RegistryConfiguration.get(), Aead::class.java)
    }
}

@Module
@InstallIn(SingletonComponent::class)
internal interface DataStoreBindings {
    @Binds
    fun sessionStore(impl: EncryptedSessionStore): SessionStore

    @Binds
    fun appearanceStore(impl: DataStoreAppearanceStore): AppearanceStore

    @Binds
    fun shareLinksStore(impl: DataStoreShareLinksStore): ShareLinksStore

    @Binds
    fun voicePreferencesStore(impl: DataStoreVoicePreferencesStore): VoicePreferencesStore

    @Binds
    fun schedulePreferencesStore(impl: DataStoreSchedulePreferencesStore): SchedulePreferencesStore

    @Binds
    fun calendarSlotsStore(impl: DataStoreCalendarSlotsStore): CalendarSlotsStore

    @Binds
    fun agentConversationStore(impl: DataStoreAgentConversationStore): AgentConversationStore
}
