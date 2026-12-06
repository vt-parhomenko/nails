package ua.nails.core.model

import java.time.LocalDate

/**
 * GET /stats/summary (architecture 7.22): appointments that start in [from]..[to] (tenant dates), by visit time.
 * [staffId] — the master it was counted for; null — the whole studio.
 */
data class StatsSummary(
    val from: LocalDate,
    val to: LocalDate,
    val staffId: String?,
    val appointments: AppointmentCounts,
    val cancellations: CancellationCounts,
    /** The sum of what was actually paid for completed appointments. */
    val revenue: Money,
    /** Null — nothing completed in the period. */
    val averageCheck: Money?,
    val topServices: List<TopService>,
    /** Every appointment of the period by channel and link label, the most frequent first. */
    val sources: List<SourceCount>,
    val clients: ClientCounts,
)

data class AppointmentCounts(
    val total: Int,
    val pending: Int,
    val confirmed: Int,
    val completed: Int,
    val cancelled: Int,
    val declined: Int,
    val noShow: Int,
)

/** Who cancelled: the client (page, Mini App, client agent), the master (app, voice agent), anyone else. */
data class CancellationCounts(val total: Int, val byClient: Int, val byStaff: Int, val byOther: Int)

/** A service of completed appointments; [visits] — in how many of them it was. */
data class TopService(val serviceId: String, val name: String, val kind: ServiceKind, val visits: Int)

/**
 * Appointments that came by [source] with the link label [referralSrc] (`qr`, `link`, `ig`, `tg` or null —
 * architecture 10.10): `qr`, `link` and `ig` of the booking page are separate rows.
 */
data class SourceCount(val source: AppointmentSource, val referralSrc: String?, val appointments: Int)

/** Clients with a visit in the period: [returning] — with a visit before it too, [new] — the rest. */
data class ClientCounts(val total: Int, val new: Int, val returning: Int)

/** State of the credits for AI and SMS (architecture 8.11). */
enum class CreditState {
    Ok,

    /** 20 % or less. */
    Low,

    /** 5 % or less. */
    Critical,

    /** The voice assistant and SMS are stopped; manual work goes on. */
    Exhausted,
    ;

    companion object {
        fun fromApi(value: String?): CreditState = when (value) {
            "low" -> Low
            "critical" -> Critical
            "exhausted" -> Exhausted
            else -> Ok
        }
    }
}

/**
 * GET /usage (plan 1.5.1): what is left of this month's credits, in percent only (the master never sees sums).
 * Shared by the whole studio.
 */
data class CreditUsage(
    val remainingPercent: Int,
    val state: CreditState,
    /** The last day of the month: the next day the rest expires and a new amount is granted. */
    val periodEndsOn: LocalDate?,
    /** The daily AI limit is used up: the voice assistant waits until midnight (Kyiv). */
    val aiDailyLimitReached: Boolean,
)
