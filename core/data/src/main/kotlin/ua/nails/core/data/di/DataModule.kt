package ua.nails.core.data.di

import dagger.Binds
import dagger.Module
import dagger.Provides
import dagger.hilt.InstallIn
import dagger.hilt.components.SingletonComponent
import javax.inject.Singleton
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.SupervisorJob
import ua.nails.core.data.AccountDataCleaner
import ua.nails.core.data.agent.AgentRepository
import ua.nails.core.data.agent.CacheVoiceRecordings
import ua.nails.core.data.agent.DefaultAgentRepository
import ua.nails.core.data.agent.VoiceRecordings
import ua.nails.core.data.AndroidPhotoPreparer
import ua.nails.core.data.DeviceVoicePreferencesRepository
import ua.nails.core.data.LandingRepository
import ua.nails.core.data.OnlineLandingRepository
import ua.nails.core.data.OnlineProfileRepository
import ua.nails.core.data.OnlineStaffRepository
import ua.nails.core.data.OnlineStatsRepository
import ua.nails.core.data.PhotoPreparer
import ua.nails.core.data.ProfileRepository
import ua.nails.core.data.StaffRepository
import ua.nails.core.data.StatsRepository
import ua.nails.core.data.VoicePreferencesRepository
import ua.nails.core.data.AppearanceRepository
import ua.nails.core.data.CachedShareRepository
import ua.nails.core.data.ShareRepository
import ua.nails.core.data.DeviceAppearanceRepository
import ua.nails.core.data.AppointmentsRepository
import ua.nails.core.data.ApplicationScope
import ua.nails.core.data.AvailabilityRepository
import ua.nails.core.data.BookingRulesRepository
import ua.nails.core.data.OnlineBookingRulesRepository
import ua.nails.core.data.OnlineScheduleRepository
import ua.nails.core.data.ScheduleRepository
import ua.nails.core.data.ClientsRepository
import ua.nails.core.data.OnlineAvailabilityRepository
import ua.nails.core.data.OnlineServicesRepository
import ua.nails.core.data.ServicesRepository
import ua.nails.core.data.CacheAccountDataCleaner
import ua.nails.core.data.DefaultClientsRepository
import ua.nails.core.data.DefaultSessionRepository
import ua.nails.core.data.OnlineAppointmentsRepository
import ua.nails.core.data.SessionRepository
import ua.nails.core.data.SessionTokenProvider
import ua.nails.core.data.calendar.CalendarRepository
import ua.nails.core.data.calendar.CalendarSlotsRepository
import ua.nails.core.data.calendar.OfflineFirstCalendarRepository
import ua.nails.core.data.calendar.CachedCalendarSlotsRepository
import ua.nails.core.data.DeviceSchedulePreferencesRepository
import ua.nails.core.data.SchedulePreferencesRepository
import ua.nails.core.data.connectivity.AndroidNetworkAvailability
import ua.nails.core.data.connectivity.ConnectivityMonitor
import ua.nails.core.data.connectivity.DefaultConnectivityMonitor
import ua.nails.core.data.connectivity.NetworkAvailability
import ua.nails.core.data.refresh.DataLayerStartup
import ua.nails.core.data.refresh.DefaultDataLayerStartup
import ua.nails.core.data.refresh.DefaultRefreshCoordinator
import ua.nails.core.data.refresh.RefreshCoordinator
import ua.nails.core.network.AuthTokenProvider

@Module
@InstallIn(SingletonComponent::class)
internal interface DataBindings {
    @Binds
    fun sessionRepository(impl: DefaultSessionRepository): SessionRepository

    @Binds
    fun appointmentsRepository(impl: OnlineAppointmentsRepository): AppointmentsRepository

    @Binds
    fun calendarRepository(impl: OfflineFirstCalendarRepository): CalendarRepository

    @Binds
    fun calendarSlotsRepository(impl: CachedCalendarSlotsRepository): CalendarSlotsRepository

    @Binds
    fun schedulePreferencesRepository(impl: DeviceSchedulePreferencesRepository): SchedulePreferencesRepository

    @Binds
    fun servicesRepository(impl: OnlineServicesRepository): ServicesRepository

    @Binds
    fun clientsRepository(impl: DefaultClientsRepository): ClientsRepository

    @Binds
    fun availabilityRepository(impl: OnlineAvailabilityRepository): AvailabilityRepository

    @Binds
    fun scheduleRepository(impl: OnlineScheduleRepository): ScheduleRepository

    @Binds
    fun bookingRulesRepository(impl: OnlineBookingRulesRepository): BookingRulesRepository

    @Binds
    fun appearanceRepository(impl: DeviceAppearanceRepository): AppearanceRepository

    @Binds
    fun shareRepository(impl: CachedShareRepository): ShareRepository

    @Binds
    fun profileRepository(impl: OnlineProfileRepository): ProfileRepository

    @Binds
    fun landingRepository(impl: OnlineLandingRepository): LandingRepository

    @Binds
    fun staffRepository(impl: OnlineStaffRepository): StaffRepository

    @Binds
    fun statsRepository(impl: OnlineStatsRepository): StatsRepository

    @Binds
    fun voicePreferencesRepository(impl: DeviceVoicePreferencesRepository): VoicePreferencesRepository

    @Binds
    fun photoPreparer(impl: AndroidPhotoPreparer): PhotoPreparer

    @Binds
    fun authTokenProvider(impl: SessionTokenProvider): AuthTokenProvider

    @Binds
    fun accountDataCleaner(impl: CacheAccountDataCleaner): AccountDataCleaner

    @Binds
    fun networkAvailability(impl: AndroidNetworkAvailability): NetworkAvailability

    @Binds
    fun connectivityMonitor(impl: DefaultConnectivityMonitor): ConnectivityMonitor

    @Binds
    fun refreshCoordinator(impl: DefaultRefreshCoordinator): RefreshCoordinator

    @Binds
    fun dataLayerStartup(impl: DefaultDataLayerStartup): DataLayerStartup

    @Binds
    fun agentRepository(impl: DefaultAgentRepository): AgentRepository

    @Binds
    fun voiceRecordings(impl: CacheVoiceRecordings): VoiceRecordings
}

@Module
@InstallIn(SingletonComponent::class)
internal object DataModule {
    @Provides
    @Singleton
    @ApplicationScope
    fun applicationScope(): CoroutineScope = CoroutineScope(SupervisorJob() + Dispatchers.Default)
}
