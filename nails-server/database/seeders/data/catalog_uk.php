<?php

/*
 * Стандартний довідник послуг (арх. 4.1, 4.3.1): дані для catalog:seed (upsert за code).
 *
 * Правила:
 * - code — незмінний ідентифікатор (^[a-z][a-z0-9_]{1,63}$), не змінюється й не використовується повторно.
 *   Прибрана з файлу позиція в БД отримує is_active = false; її код треба дописати в retired, щоб ніхто не взяв
 *   його для іншої послуги (тест перевіряє, що retired не перетинається з активними кодами).
 * - Порядок у файлі — порядок показу (position): категорії за порядком, послуги — у межах своєї категорії.
 * - kind — лише підказка для форми послуги: main (основна) або addon (додаткова). Комбо в довідник не входять.
 * - synonyms — для агента і словника STT: розмовні, суржикові й російські форми; нижній регістр, без повторів,
 *   апостроф — ASCII «'». Перевіряє tests/Unit/Catalog/CatalogDataTest.php.
 *
 * Склад — стартове припущення [П]: замовник може його виправити, майстер завжди може додати кастомну послугу.
 */

return [

    'categories' => [
        ['code' => 'manicure', 'name' => 'Манікюр'],
        ['code' => 'hand_coating', 'name' => 'Покриття нігтів на руках'],
        ['code' => 'nail_extension', 'name' => 'Нарощування нігтів'],
        ['code' => 'nail_design', 'name' => 'Дизайн нігтів'],
        ['code' => 'pedicure', 'name' => 'Педикюр'],
        ['code' => 'podology', 'name' => 'Подологія'],
        ['code' => 'hand_foot_care', 'name' => 'Догляд для рук і ніг'],
        ['code' => 'brows', 'name' => 'Брови'],
        ['code' => 'lashes', 'name' => 'Вії'],
        ['code' => 'depilation', 'name' => 'Депіляція'],
    ],

    'services' => [
        // 1. Манікюр
        ['code' => 'manicure_classic', 'category' => 'manicure', 'name' => 'Манікюр класичний (обрізний)', 'kind' => 'main',
            'synonyms' => ['манік', 'манікюр', 'маникюр', 'обрізний', 'обрезной', 'класичний манікюр', 'классический маникюр']],
        ['code' => 'manicure_hardware', 'category' => 'manicure', 'name' => 'Манікюр апаратний', 'kind' => 'main',
            'synonyms' => ['апаратний', 'аппаратный', 'апаратний манікюр', 'аппаратный маникюр', 'апаратка']],
        ['code' => 'manicure_combined', 'category' => 'manicure', 'name' => 'Манікюр комбінований', 'kind' => 'main',
            'synonyms' => ['комбі', 'комби', 'комбінований', 'комбинированный', 'комбінований манікюр', 'комбинированный маникюр']],
        ['code' => 'manicure_european', 'category' => 'manicure', 'name' => 'Манікюр європейський (необрізний)', 'kind' => 'main',
            'synonyms' => ['необрізний', 'необрезной', 'європейський', 'европейский', 'європейський манікюр', 'европейский маникюр']],
        ['code' => 'manicure_with_gel_polish', 'category' => 'manicure', 'name' => 'Манікюр із покриттям гель-лаком', 'kind' => 'main',
            'synonyms' => ['нігті', 'ногті', 'ногти', 'гель-лак', 'гель лак', 'гелька', 'шелак', 'шеллак', 'манікюр з покриттям', 'маникюр с покрытием', 'покриття']],
        ['code' => 'manicure_hygienic', 'category' => 'manicure', 'name' => 'Манікюр гігієнічний (без покриття)', 'kind' => 'main',
            'synonyms' => ['без покриття', 'без покрытия', 'гігієнічний', 'гигиенический', 'гігієнічний манікюр', 'гигиенический маникюр']],
        ['code' => 'manicure_men', 'category' => 'manicure', 'name' => 'Манікюр чоловічий', 'kind' => 'main',
            'synonyms' => ['чоловічий', 'мужской', 'чоловічий манікюр', 'мужской маникюр']],
        ['code' => 'manicure_kids', 'category' => 'manicure', 'name' => 'Манікюр дитячий', 'kind' => 'main',
            'synonyms' => ['дитячий', 'детский', 'дитячий манікюр', 'детский маникюр']],

        // 2. Покриття нігтів на руках
        ['code' => 'hand_gel_polish', 'category' => 'hand_coating', 'name' => 'Покриття гель-лаком', 'kind' => 'addon',
            'synonyms' => ['гель-лак', 'гель лак', 'гелька', 'шелак', 'шеллак', 'покриття гель-лаком', 'покрытие гель-лаком']],
        ['code' => 'hand_polish', 'category' => 'hand_coating', 'name' => 'Покриття звичайним лаком', 'kind' => 'addon',
            'synonyms' => ['лак', 'звичайний лак', 'обычный лак', 'покрити лаком']],
        ['code' => 'hand_strengthening', 'category' => 'hand_coating', 'name' => 'Зміцнення нігтів (база, гель, акригель)', 'kind' => 'addon',
            'synonyms' => ['зміцнення', 'укріплення', 'укрепление', 'зміцнення гелем', 'укрепление гелем', 'зміцнення базою', 'укрепление базой']],
        ['code' => 'hand_alignment', 'category' => 'hand_coating', 'name' => 'Вирівнювання нігтьової пластини', 'kind' => 'addon',
            'synonyms' => ['вирівнювання', 'выравнивание', 'вирівнювання пластини', 'выравнивание пластины']],
        ['code' => 'hand_coating_removal', 'category' => 'hand_coating', 'name' => 'Зняття покриття', 'kind' => 'addon',
            'synonyms' => ['зняття', 'зняти гель-лак', 'зняти покриття', 'снятие', 'снять гель-лак', 'снятие покрытия']],

        // 3. Нарощування нігтів
        ['code' => 'extension_gel', 'category' => 'nail_extension', 'name' => 'Нарощування нігтів гелем', 'kind' => 'main',
            'synonyms' => ['нарощування', 'наращивание', 'нарощені', 'наращенные', 'гель', 'нарощування гелем', 'наращивание гелем']],
        ['code' => 'extension_acrygel', 'category' => 'nail_extension', 'name' => 'Нарощування нігтів акригелем (полігелем)', 'kind' => 'main',
            'synonyms' => ['полігель', 'полигель', 'акригель', 'акрилгель', 'нарощування полігелем', 'наращивание полигелем']],
        ['code' => 'extension_acrylic', 'category' => 'nail_extension', 'name' => 'Нарощування нігтів акрилом', 'kind' => 'main',
            'synonyms' => ['акрил', 'нарощування акрилом', 'наращивание акрилом']],
        ['code' => 'extension_correction', 'category' => 'nail_extension', 'name' => 'Корекція нарощених нігтів', 'kind' => 'main',
            'synonyms' => ['корекція', 'коррекция', 'корекція нігтів', 'коррекция ногтей', 'підпил', 'подпил']],
        ['code' => 'extension_removal', 'category' => 'nail_extension', 'name' => 'Зняття нарощених нігтів', 'kind' => 'main',
            'synonyms' => ['зняти нарощені', 'зняття нарощених', 'снять наращенные', 'снятие наращенных']],
        ['code' => 'nail_repair', 'category' => 'nail_extension', 'name' => 'Ремонт нігтя (1 шт.)', 'kind' => 'addon',
            'synonyms' => ['ремонт', 'ремонт нігтя', 'ремонт ногтя', 'зламався ніготь', 'сломался ноготь']],

        // 4. Дизайн нігтів
        ['code' => 'design_french', 'category' => 'nail_design', 'name' => 'Френч', 'kind' => 'addon',
            'synonyms' => ['френч', 'французький', 'французский', 'френч манікюр', 'френч маникюр']],
        ['code' => 'design_rub', 'category' => 'nail_design', 'name' => 'Втирка', 'kind' => 'addon',
            'synonyms' => ['втирка', 'втирання', 'втирание', 'дзеркальна втирка', 'зеркальная втирка']],
        ['code' => 'design_cat_eye', 'category' => 'nail_design', 'name' => '«Котяче око»', 'kind' => 'addon',
            'synonyms' => ['котяче око', 'кошачий глаз', 'кошачий глазик']],
        ['code' => 'design_ombre', 'category' => 'nail_design', 'name' => 'Омбре (градієнт)', 'kind' => 'addon',
            'synonyms' => ['омбре', 'градієнт', 'градиент', 'растяжка']],
        ['code' => 'design_stamping', 'category' => 'nail_design', 'name' => 'Стемпінг', 'kind' => 'addon',
            'synonyms' => ['стемпінг', 'стемпинг', 'стампінг', 'стамп']],
        ['code' => 'design_painting', 'category' => 'nail_design', 'name' => 'Розпис (1 ніготь)', 'kind' => 'addon',
            'synonyms' => ['розпис', 'роспись', 'малюнок', 'рисунок', 'малювання']],
        ['code' => 'design_decor', 'category' => 'nail_design', 'name' => 'Декор: стрази, фольга, наліпки', 'kind' => 'addon',
            'synonyms' => ['стрази', 'стразы', 'наліпки', 'наклейки', 'слайдери', 'слайдеры', 'фольга', 'декор']],
        ['code' => 'design_one_nail', 'category' => 'nail_design', 'name' => 'Дизайн одного нігтя', 'kind' => 'addon',
            'synonyms' => ['дизайн', 'дизайн нігтя', 'дизайн ногтя', 'дизайн на один ніготь']],

        // 5. Педикюр
        ['code' => 'pedicure_classic', 'category' => 'pedicure', 'name' => 'Педикюр класичний', 'kind' => 'main',
            'synonyms' => ['педікюр', 'педикюр', 'педик', 'класичний педикюр', 'классический педикюр']],
        ['code' => 'pedicure_hardware', 'category' => 'pedicure', 'name' => 'Педикюр апаратний', 'kind' => 'main',
            'synonyms' => ['апаратний педикюр', 'аппаратный педикюр', 'апаратний педікюр']],
        ['code' => 'pedicure_combined', 'category' => 'pedicure', 'name' => 'Педикюр комбінований', 'kind' => 'main',
            'synonyms' => ['комбінований педикюр', 'комбинированный педикюр', 'комбі педикюр']],
        ['code' => 'pedicure_smart', 'category' => 'pedicure', 'name' => 'Педикюр SMART (диски)', 'kind' => 'main',
            'synonyms' => ['смарт', 'смарт-педикюр', 'смарт педикюр', 'смарт диски', 'диски']],
        ['code' => 'pedicure_toes_only', 'category' => 'pedicure', 'name' => 'Педикюр: лише пальці', 'kind' => 'main',
            'synonyms' => ['пальчики', 'без стоп', 'тільки пальці', 'только пальцы', 'педикюр пальчики']],
        ['code' => 'pedicure_with_gel_polish', 'category' => 'pedicure', 'name' => 'Педикюр із покриттям гель-лаком', 'kind' => 'main',
            'synonyms' => ['педикюр з гель-лаком', 'педикюр с гель-лаком', 'педикюр з покриттям', 'педикюр с покрытием']],
        ['code' => 'pedicure_men', 'category' => 'pedicure', 'name' => 'Педикюр чоловічий', 'kind' => 'main',
            'synonyms' => ['чоловічий педикюр', 'мужской педикюр']],
        ['code' => 'foot_gel_polish', 'category' => 'pedicure', 'name' => 'Покриття гель-лаком на ногах', 'kind' => 'addon',
            'synonyms' => ['гель-лак на ноги', 'гель-лак на ногах', 'гель лак на ноги', 'покриття на ногах', 'покрытие на ногах']],
        ['code' => 'foot_coating_removal', 'category' => 'pedicure', 'name' => 'Зняття покриття на ногах', 'kind' => 'addon',
            'synonyms' => ['зняття на ногах', 'зняти з ніг', 'снятие на ногах', 'снять с ног']],

        // 6. Подологія
        ['code' => 'podology_ingrown_nail', 'category' => 'podology', 'name' => 'Обробка врослого нігтя', 'kind' => 'main',
            'synonyms' => ['врослий ніготь', 'вросший ноготь', 'вріс ніготь', 'врос ноготь']],
        ['code' => 'podology_calluses', 'category' => 'podology', 'name' => 'Видалення мозолів і натоптишів', 'kind' => 'main',
            'synonyms' => ['мозолі', 'мозоли', 'натоптиші', 'натоптыши', 'мозоль']],
        ['code' => 'podology_cracked_heels', 'category' => 'podology', 'name' => 'Обробка тріщин на стопах', 'kind' => 'main',
            'synonyms' => ['тріщини', 'трещины', "п'яти", 'пятки', 'тріщини на п\'ятах']],
        ['code' => 'podology_thick_nails', 'category' => 'podology', 'name' => 'Обробка потовщених нігтів', 'kind' => 'main',
            'synonyms' => ['товсті нігті', 'толстые ногти', 'потовщені нігті', 'утолщенные ногти']],
        ['code' => 'podology_nail_prosthetics', 'category' => 'podology', 'name' => 'Протезування нігтя', 'kind' => 'main',
            'synonyms' => ['протезування', 'протезирование', 'протезування нігтя', 'протезирование ногтя']],

        // 7. Догляд для рук і ніг
        ['code' => 'care_paraffin_hands', 'category' => 'hand_foot_care', 'name' => 'Парафінотерапія для рук', 'kind' => 'addon',
            'synonyms' => ['парафін', 'парафин', 'парафінотерапія', 'парафинотерапия', 'парафін для рук']],
        ['code' => 'care_paraffin_feet', 'category' => 'hand_foot_care', 'name' => 'Парафінотерапія для ніг', 'kind' => 'addon',
            'synonyms' => ['парафін на ноги', 'парафин на ноги', 'парафін для ніг', 'парафинотерапия для ног']],
        ['code' => 'care_spa_hands', 'category' => 'hand_foot_care', 'name' => 'SPA-догляд для рук (пілінг, маска)', 'kind' => 'addon',
            'synonyms' => ['спа', 'спа для рук', 'пілінг', 'пилинг', 'маска для рук', 'скраб']],
        ['code' => 'care_spa_feet', 'category' => 'hand_foot_care', 'name' => 'SPA-догляд для ніг', 'kind' => 'addon',
            'synonyms' => ['спа для ніг', 'спа для ног', 'пілінг для ніг', 'пилинг для ног']],
        ['code' => 'care_hand_massage', 'category' => 'hand_foot_care', 'name' => 'Масаж рук', 'kind' => 'addon',
            'synonyms' => ['масаж', 'массаж', 'масаж рук', 'массаж рук']],
        ['code' => 'care_foot_massage', 'category' => 'hand_foot_care', 'name' => 'Масаж стоп', 'kind' => 'addon',
            'synonyms' => ['масаж ніг', 'массаж ног', 'масаж стоп', 'массаж стоп']],

        // 8. Брови
        ['code' => 'brows_shaping', 'category' => 'brows', 'name' => 'Корекція брів', 'kind' => 'main',
            'synonyms' => ['брови', 'корекція брів', 'коррекция бровей', 'щипання', 'выщипывание', 'бровки']],
        ['code' => 'brows_tinting', 'category' => 'brows', 'name' => 'Фарбування брів (фарба, хна)', 'kind' => 'main',
            'synonyms' => ['хна', 'фарбування брів', 'окрашивание бровей', 'покраска бровей', 'фарба для брів']],
        ['code' => 'brows_lamination', 'category' => 'brows', 'name' => 'Ламінування брів', 'kind' => 'main',
            'synonyms' => ['ламінування брів', 'ламинирование бровей', 'ламінування бровей', 'долговременная укладка']],
        ['code' => 'brows_architecture', 'category' => 'brows', 'name' => 'Архітектура брів', 'kind' => 'main',
            'synonyms' => ['архітектура', 'архитектура', 'архітектура брів', 'архитектура бровей']],

        // 9. Вії
        ['code' => 'lashes_classic', 'category' => 'lashes', 'name' => 'Нарощування вій (класика)', 'kind' => 'main',
            'synonyms' => ['вії', 'реснички', 'ресницы', 'наращивание ресниц', 'нарощування вій', 'класика']],
        ['code' => 'lashes_volume', 'category' => 'lashes', 'name' => "Нарощування вій (об'єм 2D і більше)", 'kind' => 'main',
            'synonyms' => ['2d', '3d', "об'єм", 'объем', "об'ємне нарощування", 'объемное наращивание']],
        ['code' => 'lashes_correction', 'category' => 'lashes', 'name' => 'Корекція нарощених вій', 'kind' => 'main',
            'synonyms' => ['корекція вій', 'коррекция ресниц']],
        ['code' => 'lashes_removal', 'category' => 'lashes', 'name' => 'Зняття нарощених вій', 'kind' => 'main',
            'synonyms' => ['зняти вії', 'зняття вій', 'снять ресницы', 'снятие ресниц']],
        ['code' => 'lashes_lamination', 'category' => 'lashes', 'name' => 'Ламінування вій', 'kind' => 'main',
            'synonyms' => ['ламінування вій', 'ламинирование ресниц', 'ламінування']],
        ['code' => 'lashes_tinting', 'category' => 'lashes', 'name' => 'Фарбування вій', 'kind' => 'main',
            'synonyms' => ['фарбування вій', 'окрашивание ресниц', 'покраска ресниц']],

        // 10. Депіляція
        ['code' => 'sugaring_legs_full', 'category' => 'depilation', 'name' => 'Шугаринг: ноги повністю', 'kind' => 'main',
            'synonyms' => ['шугаринг', 'шугарінг', 'шугаринг ніг', 'шугаринг ног', 'депіляція', 'депиляция', 'ноги повністю']],
        ['code' => 'sugaring_shins', 'category' => 'depilation', 'name' => 'Шугаринг: гомілки', 'kind' => 'main',
            'synonyms' => ['гомілки', 'голени', 'шугаринг гомілок', 'шугаринг голеней']],
        ['code' => 'sugaring_armpits', 'category' => 'depilation', 'name' => 'Шугаринг: пахви', 'kind' => 'main',
            'synonyms' => ['пахви', 'подмышки', 'шугаринг пахв', 'шугаринг подмышек']],
        ['code' => 'sugaring_bikini_deep', 'category' => 'depilation', 'name' => 'Шугаринг: глибоке бікіні', 'kind' => 'main',
            'synonyms' => ['бікіні', 'бикини', 'глибоке бікіні', 'глубокое бикини']],
        ['code' => 'sugaring_arms', 'category' => 'depilation', 'name' => 'Шугаринг: руки', 'kind' => 'main',
            'synonyms' => ['руки шугаринг', 'шугаринг рук', 'шугаринг руки']],
        ['code' => 'wax_zone', 'category' => 'depilation', 'name' => 'Депіляція воском (одна зона)', 'kind' => 'main',
            'synonyms' => ['віск', 'воск', 'восковая депиляция', 'воскова депіляція']],
    ],

    // Прибрані коди: у БД вони деактивовані, повторно їх не використовувати (арх. 4.3.1).
    'retired' => [],

];
