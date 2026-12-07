package ua.nails.feature.services

import java.io.IOException
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.test.runTest
import kotlinx.serialization.json.JsonArray
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.JsonPrimitive
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import ua.nails.core.model.CatalogCategory
import ua.nails.core.model.CatalogItem
import ua.nails.core.model.MembershipRole
import ua.nails.core.model.Money
import ua.nails.core.model.Patch
import ua.nails.core.model.Service
import ua.nails.core.model.ServiceChanges
import ua.nails.core.model.ServiceKind
import ua.nails.core.model.Session
import ua.nails.core.model.StaffMember
import ua.nails.core.model.StaffServiceSetting
import ua.nails.core.model.TenantMode
import ua.nails.core.model.TenantUi
import ua.nails.core.network.ApiError
import ua.nails.core.network.Problem
import ua.nails.core.network.ProblemCode
import ua.nails.core.testing.FakeServicesRepository
import ua.nails.core.testing.FakeSessionRepository
import ua.nails.core.testing.MainDispatcherRule
import ua.nails.core.testing.TestCalendar.KYIV
import ua.nails.core.ui.error.UserError

class ServicesViewModelsTest {
    @get:Rule
    val main = MainDispatcherRule()

    private val owner = TenantUi(TenantMode.Solo, MembershipRole.Owner, ownStaffId = "s1")
    private val sessions = FakeSessionRepository(Session("Олена", "Студія", KYIV, tenantUi = owner))

    private val manicure = CatalogCategory(
        "cat-m",
        "manicure",
        "Манікюр",
        listOf(
            CatalogItem("ci-1", "manicure_with_gel_polish", "Манікюр із покриттям гель-лаком", "cat-m", ServiceKind.Main, listOf("нігті", "гель-лак", "гелька", "шелак")),
            CatalogItem("ci-2", "manicure_hygienic", "Манікюр гігієнічний (без покриття)", "cat-m", ServiceKind.Main, listOf("без покриття")),
        ),
    )
    private val coating = CatalogCategory(
        "cat-c",
        "hand_coating",
        "Покриття нігтів на руках",
        listOf(CatalogItem("ci-3", "hand_coating_removal", "Зняття покриття", "cat-c", ServiceKind.Addon, listOf("зняття", "зняти гель-лак"))),
    )

    private fun service(
        id: String,
        name: String,
        kind: ServiceKind = ServiceKind.Main,
        category: String? = "cat-m",
        position: Int = 1,
        minutes: Int = 60,
        price: Long = 40_000,
        addons: List<String> = emptyList(),
        items: List<String> = emptyList(),
    ) = Service(
        id = id,
        kind = kind,
        name = name,
        durationMin = minutes,
        price = Money(price, "UAH"),
        priceIsFrom = false,
        isActive = true,
        position = position,
        addonIds = addons,
        catalogCategoryId = category,
        comboItemIds = items,
        version = 3,
    )

    private val gel = service("s-gel", "Манікюр з гель-лаком", position = 1, minutes = 90, price = 65_000, addons = listOf("s-rem"))
    private val hygienic = service("s-hyg", "Манікюр гігієнічний", position = 2)
    private val express = service("s-exp", "Експрес-манікюр", category = null, position = 3, minutes = 45, price = 30_000)
    private val removal = service("s-rem", "Зняття покриття", ServiceKind.Addon, category = "cat-c", position = 4, minutes = 15, price = 10_000)

    private fun repository() = FakeServicesRepository(listOf(gel, hygienic, express, removal)).apply { catalog = listOf(manicure, coating) }

    private fun error422(vararg fields: Pair<String, String>) = ApiError.Http(
        422,
        Problem(422, ProblemCode.VALIDATION_FAILED, "Перевірте", null, fields.associate { (k, v) -> k to listOf(v) }, JsonObject(emptyMap())),
    )

    // «Послуги».

    @Test
    fun servicesAreGroupedByCatalogCategoryWithOtherLast() {
        val vm = ServicesViewModel(sessions, repository())
        vm.onVisible()

        val groups = vm.state.value.groups
        assertEquals(listOf("Манікюр", "Покриття нігтів на руках", null), groups.map { it.title })
        assertEquals(listOf("s-gel", "s-hyg"), groups.first().services.map { it.id })
        assertEquals(listOf("s-exp"), groups.last().services.map { it.id })
    }

    @Test
    fun moveDownSwapsWithTheNeighbourInTheGroupAndSendsOnlyChangedPositions() {
        val repository = repository()
        val vm = ServicesViewModel(sessions, repository)
        vm.onVisible()

        vm.moveDown("s-gel")

        assertEquals(
            listOf(Triple("s-hyg", 3L, ServiceChanges(position = 1)), Triple("s-gel", 3L, ServiceChanges(position = 2))),
            repository.updates.sortedBy { it.third.position },
        )
        assertEquals(listOf("s-hyg", "s-gel"), vm.state.value.groups.first().services.map { it.id })
        assertFalse(vm.state.value.isBusy)
    }

    @Test
    fun turningOffAndOnlineGoAsOnePatchAndAFailureReloads() = runTest(main.dispatcher) {
        val repository = repository()
        val vm = ServicesViewModel(sessions, repository)
        vm.onVisible()

        vm.setActive("s-exp", false)
        vm.setOnline("s-gel", false)
        assertFalse(vm.state.value.services.first { it.id == "s-exp" }.isActive)
        assertFalse(vm.state.value.services.first { it.id == "s-gel" }.isBookableOnline)

        repository.failOn["update s-hyg"] = ApiError.Http(412, Problem(412, ProblemCode.VERSION_MISMATCH, null, null))
        val loads = repository.listCalls
        vm.setActive("s-hyg", false)
        assertEquals(ServicesEffect.ShowError(UserError.Stale), vm.effects.first())
        assertEquals("re-read after the failure", loads + 1, repository.listCalls)
    }

    @Test
    fun aStudioMasterCannotChangeTheList() {
        sessions.state.value = Session("Ірина", "Студія", KYIV, tenantUi = TenantUi(TenantMode.Studio, MembershipRole.Master))
        val repository = repository()
        val vm = ServicesViewModel(sessions, repository)
        vm.onVisible()

        vm.moveDown("s-gel")
        vm.setActive("s-gel", false)

        assertTrue(repository.updates.isEmpty())
    }

    @Test
    fun listFailureOffersARetry() {
        val repository = repository().apply { loadFailure = ApiError.Network(IOException("offline")) }
        val vm = ServicesViewModel(sessions, repository)
        vm.onVisible()
        assertEquals(UserError.Network, vm.state.value.loadError)

        repository.loadFailure = null
        vm.reload()
        assertNull(vm.state.value.loadError)
        assertEquals(4, vm.state.value.services.size)
    }

    // The catalog and the form's pure parts.

    @Test
    fun catalogSearchFindsByNameAndEverydayFormsAndIgnoresHyphens() {
        val catalog = listOf(manicure, coating)
        assertEquals(listOf("ci-1"), searchCatalog(catalog, "гелька").flatMap { it.second }.map { it.id })
        assertEquals(listOf("ci-1", "ci-3"), searchCatalog(catalog, "гель лак").flatMap { it.second }.map { it.id })
        assertEquals(listOf("ci-2"), searchCatalog(catalog, "Гігієнічний манікюр").flatMap { it.second }.map { it.id })
        assertEquals("all for an empty query", 3, searchCatalog(catalog, " ").sumOf { it.second.size })
        assertTrue(searchCatalog(catalog, "педикюр").isEmpty())
    }

    @Test
    fun changesHoldOnlyWhatDiffersAndAnEmptyBreakGoesBackToTheRules() {
        val base = gel.copy(bufferAfterMin = 15, description = "Опис", catalogServiceId = "ci-1")
        val draft = ServiceDraft.of(base, listOf(base), emptyList(), emptyMap())
        assertTrue(draft.changesFrom(base).isEmpty)

        val changed = draft.copy(name = " Манікюр із гель-лаком ", bufferAfter = "", price = "700", description = "", categoryId = "cat-c")
        assertEquals(
            ServiceChanges(name = "Манікюр із гель-лаком", description = Patch(null), priceMinor = 70_000, bufferAfterMin = Patch(null)),
            changed.changesFrom(base),
        )
        assertEquals(setOf(ServiceField.Price), draft.copy(price = "6,505").invalid)
        assertEquals(setOf(ServiceField.Duration), draft.copy(duration = "0").invalid)
        assertTrue("an add-on may take no time", draft.copy(kind = ServiceKind.Addon, duration = "0").invalid.isEmpty())
    }

    @Test
    fun everydayNamesAreComparedTheWayTheServerStoresThem() {
        assertEquals(listOf("манік", "гелька"), normalizedAliases(listOf(" Манік ", "манік", "Гелька", "")))
        assertEquals(listOf("п'ять"), normalizedAliases(listOf("п’ять")))
    }

    // The form.

    @Test
    fun aCatalogItemFillsNameKindAndCategoryAndIsCreatedWithAddonsAndNames() = runTest(main.dispatcher) {
        val repository = repository()
        val vm = ServiceFormViewModel(ServiceFormKey(), sessions, repository)
        assertTrue(vm.state.value.choosing)
        vm.onQuery("гелька")
        assertEquals(listOf("ci-1"), vm.state.value.catalogMatches.flatMap { it.second }.map { it.id })

        vm.chooseCatalogItem(manicure.items.first())
        val draft = vm.state.value.draft
        assertFalse(vm.state.value.choosing)
        assertEquals("Манікюр із покриттям гель-лаком", draft.name)
        assertEquals("cat-m", draft.categoryId)
        assertEquals("Манікюр", vm.state.value.categoryName)
        assertFalse("duration and price are the master's", vm.state.value.canSave)

        vm.edit { it.copy(duration = "90", price = "650", bufferAfter = "15") }
        vm.toggleAddon("s-rem")
        vm.onAliasInput("Гелька")
        vm.addAlias()
        vm.save()

        val created = repository.created.single()
        assertEquals(ServiceKind.Main, created.kind)
        assertEquals("ci-1", created.catalogServiceId)
        assertEquals(90, created.durationMin)
        assertEquals(65_000L, created.priceMinor)
        assertEquals(15, created.bufferAfterMin)
        assertEquals(listOf("s-rem"), created.addonIds)
        assertEquals(listOf("гелька"), created.aliases)
        assertEquals("one call for a plain new service", listOf("create"), repository.calls.filter { it !in setOf("services", "catalog") })
        assertEquals(ServiceFormEffect.Done, vm.effects.first())
    }

    @Test
    fun anOwnServiceTakesTheSearchedWordsAndAnOptionalCategory() {
        val vm = ServiceFormViewModel(ServiceFormKey(), sessions, repository())
        vm.onQuery("японський манікюр")
        vm.chooseOwn()
        assertEquals("Японський манікюр", vm.state.value.draft.name)
        assertNull(vm.state.value.draft.catalogServiceId)
        assertNull("«Інше» until a category is picked", vm.state.value.draft.categoryId)

        vm.changeChoice()
        assertTrue(vm.state.value.choosing)
    }

    @Test
    fun aNewAddOnIsPutIntoTheServicesItGoesWith() = runTest(main.dispatcher) {
        val repository = repository()
        val vm = ServiceFormViewModel(ServiceFormKey(), sessions, repository)
        vm.chooseOwn()
        vm.setKind(ServiceKind.Addon)
        vm.edit { it.copy(name = "Дизайн", duration = "0", price = "50") }
        vm.toggleParent("s-hyg")
        vm.toggleParent("s-gel")
        vm.toggleParent("s-gel")
        vm.save()

        assertEquals(ServiceKind.Addon, repository.created.single().kind)
        assertTrue("an add-on has no add-ons", repository.created.single().addonIds.isEmpty())
        val newId = repository.services.first { it.name == "Дизайн" }.id
        assertEquals(listOf(newId), repository.services.first { it.id == "s-hyg" }.addonIds)
        assertEquals("untouched", listOf("s-rem"), repository.services.first { it.id == "s-gel" }.addonIds)
        assertEquals(ServiceFormEffect.Done, vm.effects.first())
    }

    @Test
    fun aComboTakesItsPartsAndTheirSumOnRequest() {
        val vm = ServiceFormViewModel(ServiceFormKey(), sessions, repository())
        vm.chooseOwn()
        vm.setKind(ServiceKind.Combo)
        vm.toggleComboItem("s-gel")
        assertEquals(setOf(ServiceField.Name, ServiceField.Duration, ServiceField.Price, ServiceField.ComboItems), vm.state.value.draft.invalid)
        vm.toggleComboItem("s-rem")
        assertEquals(105 to Money(75_000, "UAH"), vm.state.value.comboSum)

        vm.useComboSum()

        assertEquals("105", vm.state.value.draft.duration)
        assertEquals("750", vm.state.value.draft.price)
        assertTrue("combos are offered with combos too", vm.state.value.addonCandidates.any { it.id == "s-rem" })
    }

    @Test
    fun anEditSendsOnlyWhatChangedAndAStaleVersionIsReRead() = runTest(main.dispatcher) {
        val repository = repository()
        val vm = ServiceFormViewModel(ServiceFormKey("s-gel"), sessions, repository)
        assertFalse(vm.state.value.choosing)
        assertEquals("90", vm.state.value.draft.duration)
        assertEquals(setOf<String>(), vm.state.value.draft.parentIds)
        assertFalse("nothing changed", vm.state.value.canSave)

        repository.failOn["update s-gel"] = ApiError.Http(412, Problem(412, ProblemCode.VERSION_MISMATCH, null, null))
        vm.edit { it.copy(price = "700") }
        vm.toggleAddon("s-rem")
        vm.save()
        assertEquals(ServiceFormEffect.ShowError(UserError.Stale), vm.effects.first())
        assertEquals("the edit stays", "700", vm.state.value.draft.price)

        vm.save()
        assertEquals(ServiceFormEffect.Done, vm.effects.first())
        val (_, version, changes) = repository.updates.single()
        assertEquals("the re-read version", 3L, version)
        assertEquals(ServiceChanges(priceMinor = 70_000), changes)
        assertEquals(emptyList<String>(), repository.services.first { it.id == "s-gel" }.addonIds)
    }

    @Test
    fun afterAPartialFailureTheNextSaveSendsOnlyTheRest() = runTest(main.dispatcher) {
        val repository = repository()
        val vm = ServiceFormViewModel(ServiceFormKey(), sessions, repository)
        vm.chooseOwn()
        vm.setKind(ServiceKind.Addon)
        vm.edit { it.copy(name = "Парафін", duration = "15", price = "150") }
        vm.toggleParent("s-hyg")
        repository.failOn["addons s-hyg"] = ApiError.Network(IOException("lost"))

        vm.save()
        assertEquals(ServiceFormEffect.ShowError(UserError.Network), vm.effects.first())
        assertTrue("created, now an edit", vm.state.value.base != null)

        vm.save()
        assertEquals("no second service", 1, repository.created.size)
        assertEquals(ServiceFormEffect.Done, vm.effects.first())
        assertEquals(1, repository.services.first { it.id == "s-hyg" }.addonIds.size)
    }

    @Test
    fun studioOwnerSetsWhoDoesTheServiceAndAtWhatPrice() = runTest(main.dispatcher) {
        val studio = TenantUi(TenantMode.Studio, MembershipRole.Owner, ownStaffId = "m1", staff = listOf(StaffMember("m1", "Олена"), StaffMember("m2", "Ірина")))
        sessions.state.value = Session("Олена", "Студія", KYIV, tenantUi = studio)
        val repository = repository().apply { staffSettings["m2"] = listOf(StaffServiceSetting("s-hyg", isEnabled = false)) }
        val vm = ServiceFormViewModel(ServiceFormKey("s-gel"), sessions, repository)
        assertEquals(listOf("m1", "m2"), vm.state.value.staff.map { it.id })
        assertEquals(StaffDraft(), vm.state.value.draft.staff["m2"])

        vm.setStaff("m2") { it.copy(price = "700", duration = "100") }
        vm.save()

        val (staffId, settings) = repository.staffPuts.single()
        assertEquals("m2", staffId)
        assertTrue("other services of the master stay", StaffServiceSetting("s-hyg", isEnabled = false) in settings)
        assertTrue(StaffServiceSetting("s-gel", true, 70_000, 100) in settings)
        assertEquals(ServiceFormEffect.Done, vm.effects.first())
    }

    @Test
    fun aPartOfAComboIsNotDeletedAndFieldErrorsLandOnFields() = runTest(main.dispatcher) {
        val repository = repository()
        val vm = ServiceFormViewModel(ServiceFormKey("s-rem"), sessions, repository)
        val combos = JsonObject(mapOf("combos" to JsonArray(listOf(JsonObject(mapOf("id" to JsonPrimitive("c1"), "name" to JsonPrimitive("Манікюр і зняття")))))))
        repository.failOn["delete"] = ApiError.Http(409, Problem(409, ProblemCode.SERVICE_IN_USE, null, null, extensions = combos))

        vm.delete()
        assertEquals(ServiceFormEffect.ShowMessage(R.string.service_in_use, "«Манікюр і зняття»"), vm.effects.first())

        repository.failOn["update"] = error422("name" to "Така назва задовга")
        vm.edit { it.copy(name = "Зняття") }
        vm.save()
        assertEquals("Така назва задовга", vm.state.value.fieldErrors[ServiceField.Name])
        vm.edit { it.copy(name = "Зняття гель-лаку") }
        assertNull("the message goes once the field changes", vm.state.value.fieldErrors[ServiceField.Name])
    }

    @Test
    fun aStudioMasterSeesTheServiceReadOnly() {
        sessions.state.value = Session("Ірина", "Студія", KYIV, tenantUi = TenantUi(TenantMode.Studio, MembershipRole.Master))
        val repository = repository()
        val vm = ServiceFormViewModel(ServiceFormKey("s-gel"), sessions, repository)

        vm.edit { it.copy(price = "1") }

        assertEquals("650", vm.state.value.draft.price)
        assertFalse(vm.state.value.canSave)
        assertTrue("no per-master settings for a master", vm.state.value.staff.isEmpty())
    }
}
