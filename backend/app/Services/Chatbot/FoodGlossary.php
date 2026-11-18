<?php

namespace App\Services\Chatbot;

/**
 * General food knowledge for questions like "What is kinilaw?" or "What's the difference
 * between ramen and udon?". This is encyclopedic background only; whether a dish is on
 * a DineAI menu, and at what price, always comes from the database.
 */
final class FoodGlossary
{
    /**
     * key => [aliases, origin, English description, Tagalog description]
     *
     * @var array<string, array{0: list<string>, 1: string, 2: string, 3: string}>
     */
    private const DISHES = [
        'adobo' => [['adobo'], 'Filipino', 'meat (usually chicken or pork) braised in vinegar, soy sauce, garlic, bay leaves and peppercorns — tangy, salty and garlicky', 'karne (kadalasang manok o baboy) na niluto sa suka, toyo, bawang, laurel at paminta — maasim-alat at malasa'],
        'sinigang' => [['sinigang'], 'Filipino', 'a sour soup, usually soured with tamarind, with pork, shrimp or fish and vegetables like kangkong and radish', 'maasim na sabaw, kadalasang may sampalok, na may baboy, hipon o isda at gulay tulad ng kangkong at labanos'],
        'kinilaw' => [['kinilaw'], 'Filipino', 'raw fish or seafood "cooked" in vinegar or calamansi with onion, ginger and chili — similar to ceviche', 'hilaw na isda o lamang-dagat na binabad sa suka o kalamansi kasama ang sibuyas, luya at sili'],
        'bicol express' => [['bicol express'], 'Filipino (Bicol)', 'pork stewed in coconut milk with shrimp paste and plenty of chili, so it is creamy and spicy', 'baboy na niluto sa gata, bagoong at maraming sili — malapot at maanghang'],
        'laing' => [['laing'], 'Filipino (Bicol)', 'dried taro leaves slow-cooked in coconut milk with chili and sometimes pork or shrimp', 'pinatuyong dahon ng gabi na niluto sa gata at sili, minsan may baboy o hipon'],
        'pinakbet' => [['pinakbet', 'pakbet'], 'Filipino (Ilocano)', 'mixed vegetables such as squash, eggplant, okra and bitter gourd sautéed with shrimp paste', 'halo-halong gulay tulad ng kalabasa, talong, okra at ampalaya na ginisa sa bagoong'],
        'kare-kare' => [['kare-kare', 'kare kare'], 'Filipino', 'oxtail and vegetables in a thick peanut sauce, eaten with shrimp paste on the side', 'buntot ng baka at gulay sa malapot na sarsang mani, kinakain kasama ang bagoong'],
        'bulalo' => [['bulalo'], 'Filipino (Batangas)', 'a clear beef shank and bone-marrow soup with corn and vegetables', 'malinaw na sabaw ng bulalo ng baka na may utak ng buto, mais at gulay'],
        'sisig' => [['sisig'], 'Filipino (Pampanga)', 'chopped pork (often face and ears) grilled then fried with onion, chili and calamansi, usually served sizzling', 'tinadtad na baboy na inihaw at prinito kasama ang sibuyas, sili at kalamansi, kadalasang nasa sizzling plate'],
        'lechon kawali' => [['lechon kawali'], 'Filipino', 'pork belly boiled then deep-fried until the skin is crackling-crisp, served with liver sauce or vinegar', 'liempo na pinakuluan at prinito hanggang lumutong ang balat, may sarsa o suka'],
        'crispy pata' => [['crispy pata'], 'Filipino', 'a whole pork leg deep-fried until crisp, usually shared and dipped in soy-vinegar', 'buong pata ng baboy na prinito hanggang lumutong, kadalasang pang-share at may sawsawang toyo at suka'],
        'tinola' => [['tinola'], 'Filipino', 'a light ginger broth with chicken, green papaya or chayote and chili leaves', 'magaan na sabaw na may luya, manok, papaya o sayote at dahon ng sili'],
        'tapsilog' => [['tapsilog'], 'Filipino', 'a breakfast plate of beef tapa (cured beef), garlic fried rice (sinangag) and a fried egg (itlog)', 'almusal na tapa, sinangag at itlog'],
        'silog' => [['silog'], 'Filipino', 'any rice plate with garlic fried rice (sinangag) and a fried egg (itlog), named after the meat: tapsilog, longsilog, tocilog', 'kanin na sinangag at itlog na may ulam — tapsilog, longsilog, tocilog'],
        'pancit' => [['pancit', 'pansit', 'pancit canton', 'pansit canton', 'palabok', 'pansit palabok', 'bihon'], 'Filipino', 'stir-fried or sauced noodles (canton, bihon, palabok and more), traditionally served at birthdays for long life', 'ginisang noodles (canton, bihon, palabok at iba pa), karaniwang handa sa kaarawan para sa mahabang buhay'],
        'lomi' => [['lomi'], 'Filipino (Batangas)', 'thick egg noodles in a hearty, slightly thick broth with meat, liver and vegetables', 'makapal na miki sa malapot na sabaw na may karne, atay at gulay'],
        'goto' => [['goto', 'arroz caldo', 'lugaw'], 'Filipino', 'rice porridge cooked with ginger; goto has beef tripe, arroz caldo has chicken', 'lugaw na may luya; ang goto ay may tuwalya ng baka, ang arroz caldo ay may manok'],
        'batchoy' => [['batchoy'], 'Filipino (Iloilo)', 'noodle soup with pork, liver, crushed chicharon and a rich broth', 'noodle soup na may baboy, atay, dinurog na chicharon at malinamnam na sabaw'],
        'halo-halo' => [['halo-halo', 'halo halo'], 'Filipino', 'shaved ice with evaporated milk, sweet beans, fruit, leche flan and ube, mixed before eating', 'dinurog na yelo na may gatas, matamis na beans, prutas, leche flan at ube na hinahalo bago kainin'],
        'leche flan' => [['leche flan'], 'Filipino', 'a rich caramel custard made with egg yolks and milk', 'malambot na custard ng pula ng itlog at gatas na may karamelo'],
        'turon' => [['turon'], 'Filipino', 'sliced saba banana (often with jackfruit) wrapped in a spring-roll wrapper, fried and coated in caramelized sugar', 'saging na saba (minsan may langka) na binalot sa lumpia wrapper, prinito at may karamelong asukal'],
        'lumpia' => [['lumpia', 'lumpiang shanghai'], 'Filipino', 'spring rolls; lumpiang shanghai is the small fried kind filled with ground pork', 'spring roll; ang lumpiang shanghai ay maliit na prito na may giniling na baboy'],
        'bibingka' => [['bibingka'], 'Filipino', 'a rice cake baked in banana leaves, often topped with salted egg and cheese', 'kakaning bigas na niluto sa dahon ng saging, may itlog na maalat at keso'],
        'kwek-kwek' => [['kwek-kwek', 'kwek kwek'], 'Filipino street food', 'quail eggs coated in orange batter and deep-fried, eaten with spiced vinegar', 'itlog ng pugo na binalot sa kulay-kahel na batter at prinito, may sukang maanghang'],
        'chicken inasal' => [['inasal', 'chicken inasal'], 'Filipino (Bacolod)', 'chicken marinated in calamansi, lemongrass and annatto, then grilled over charcoal', 'manok na binabad sa kalamansi, tanglad at atsuete saka inihaw sa uling'],
        'paksiw' => [['paksiw'], 'Filipino', 'fish or meat simmered in vinegar with garlic and ginger', 'isda o karne na niluto sa suka, bawang at luya'],
        'ramen' => [['ramen'], 'Japanese', 'thin, springy wheat noodles (made with alkaline water) in a rich broth such as tonkotsu, shoyu, miso or shio, topped with pork, egg and scallions', 'manipis at makunat na noodles na trigo sa malinamnam na sabaw tulad ng tonkotsu, shoyu, miso o shio, may baboy, itlog at sibuyas na mura'],
        'udon' => [['udon'], 'Japanese', 'thick, soft and chewy wheat noodles, usually in a mild, light dashi-and-soy broth', 'makapal, malambot at makunat na noodles na trigo, kadalasang nasa magaan na sabaw na dashi at toyo'],
        'soba' => [['soba'], 'Japanese', 'thin buckwheat noodles served hot in broth or cold with a dipping sauce', 'manipis na noodles na buckwheat, mainit sa sabaw o malamig na may sawsawan'],
        'sushi' => [['sushi'], 'Japanese', 'vinegared rice with fish, seafood or vegetables, rolled in seaweed or topped as nigiri', 'kaning may suka na may isda, lamang-dagat o gulay, binalot sa seaweed o nakapatong'],
        'tempura' => [['tempura'], 'Japanese', 'shrimp or vegetables in a very light, crisp batter, deep-fried', 'hipon o gulay sa magaan at malutong na batter na prinito'],
        'samgyupsal' => [['samgyupsal', 'samgyup'], 'Korean', 'thick pork belly slices grilled at the table and eaten wrapped in lettuce with side dishes', 'makapal na hiwa ng liempo na iniihaw sa mesa at binabalot sa lettuce kasama ang side dishes'],
        'bibimbap' => [['bibimbap'], 'Korean', 'a rice bowl topped with vegetables, meat, a fried egg and spicy gochujang, mixed before eating', 'kanin na may gulay, karne, itlog at maanghang na gochujang na hinahalo bago kainin'],
        'kimchi' => [['kimchi'], 'Korean', 'fermented napa cabbage with chili, garlic and ginger — sour, spicy and crunchy', 'binurong repolyo na may sili, bawang at luya — maasim, maanghang at malutong'],
        'siomai' => [['siomai'], 'Chinese', 'steamed dumplings, usually filled with pork or shrimp, eaten with soy-calamansi and chili garlic', 'steamed dumplings na may baboy o hipon, may toyo at kalamansi at chili garlic'],
        'siopao' => [['siopao'], 'Chinese-Filipino', 'a soft steamed bun filled with asado (sweet pork) or bola-bola (meatball)', 'malambot na steamed bun na may asado o bola-bola'],
        'chopsuey' => [['chopsuey', 'chop suey'], 'Chinese-Filipino', 'stir-fried mixed vegetables with meat or seafood in a light sauce', 'ginisang halo-halong gulay na may karne o lamang-dagat sa magaan na sarsa'],
        'pizza' => [['pizza'], 'Italian', 'a flat baked dough with tomato sauce, cheese and toppings', 'lapad na tinapay na may tomato sauce, keso at toppings'],
        'carbonara' => [['carbonara'], 'Italian', 'pasta in a sauce of egg, cheese and cured pork; the Filipino version is usually creamy', 'pasta sa sarsa ng itlog, keso at bacon; ang Pinoy version ay kadalasang creamy'],
        'spaghetti' => [['spaghetti'], 'Italian (Filipino-style)', 'long pasta; Filipino spaghetti has a sweet tomato sauce with hotdog slices', 'mahabang pasta; ang Pinoy spaghetti ay may matamis na tomato sauce at hotdog'],
        'tacos' => [['tacos', 'taco'], 'Mexican', 'folded tortillas filled with meat, salsa, onion and cilantro', 'tinuping tortilla na may karne, salsa, sibuyas at wansoy'],
        'burger' => [['burger', 'burgers', 'hamburger'], 'American', 'a grilled patty in a bun with vegetables and sauces', 'inihaw na patty sa tinapay na may gulay at sarsa'],
        'milk tea' => [['milk tea', 'milktea'], 'Taiwanese', 'sweetened tea with milk, often with chewy tapioca pearls', 'matamis na tsaa na may gatas, kadalasang may tapioca pearls'],
    ];

    /**
     * Dish keys whose aliases appear in the text, longest aliases first.
     *
     * @return list<string>
     */
    public static function mentioned(string $text): array
    {
        $text = mb_strtolower($text);
        $found = [];
        foreach (self::DISHES as $key => [$aliases]) {
            foreach ($aliases as $alias) {
                if (preg_match('/(?<![\p{L}])'.preg_quote($alias, '/').'(?![\p{L}])/u', $text)) {
                    $found[$key] = mb_strpos($text, $alias);
                    break;
                }
            }
        }
        asort($found);

        return array_keys($found);
    }

    /**
     * @return array{name: string, origin: string, description: string}|null
     */
    public static function describe(string $dish, string $lang = 'en'): ?array
    {
        $key = self::key($dish);
        if ($key === null) {
            return null;
        }
        [, $origin, $en, $tl] = self::DISHES[$key];

        return ['name' => self::title($key), 'origin' => $origin, 'description' => $lang === 'tl' ? $tl : $en];
    }

    private static function key(string $dish): ?string
    {
        $dish = mb_strtolower(trim($dish));
        if (isset(self::DISHES[$dish])) {
            return $dish;
        }
        foreach (self::DISHES as $key => [$aliases]) {
            if (in_array($dish, $aliases, true)) {
                return $key;
            }
        }

        return null;
    }

    private static function title(string $key): string
    {
        return mb_convert_case($key, MB_CASE_TITLE);
    }
}
