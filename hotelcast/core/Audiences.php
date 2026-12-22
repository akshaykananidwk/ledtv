<?php
declare(strict_types=1);

/**
 * 2.10.8 landing pages per audience (for.php, pretty URL /for/{slug} via .htaccess): one page each for
 * the audiences the home page already names — temples, restaurants, clinics, schools, hotels. Every text
 * is an English key translated in lang/{gu,hi}_audiences.php; the screenshot is a real capture of the
 * display app on a TV (assets/landing/for/{slug}.jpg). The same list feeds sitemap.xml.
 */
final class Audiences
{
    /**
     * slug => icon, colour class, name (the home page use-case title), page title, meta description,
     * h1, lead, features [icon, title, text], screenshot [file, width, height, alt, caption, frame tv|phone],
     * related display apps, FAQ [question, answer].
     */
    public const ALL = [
        'temples' => [
            'icon' => 'bi-brightness-alt-high', 'color' => 'c-saffron', 'name' => 'Temples & religious places',
            'title' => 'Live darshan and darshan timings on temple TVs',
            'description' => 'Show the live aarti and darshan, darshan timings with the current darshan highlighted, panchang and festival countdowns on every TV of your temple. Change it from your phone.',
            'h1' => 'Live darshan and darshan timings on every temple TV',
            'lead' => 'Show the live aarti and darshan stream, today\'s darshan timings with the current darshan highlighted, the panchang and festival countdowns on every TV in the temple — and change them from your phone.',
            'features' => [
                ['bi-broadcast', 'Live darshan', 'Play the live aarti or darshan camera stream on all TVs at once. It reconnects by itself when the internet comes back.'],
                ['bi-clock-history', 'Darshan timings', 'Enter the timings once. The TV highlights the darshan going on right now and greys out the ones that are over.'],
                ['bi-calendar-heart', 'Panchang and festivals', 'Daily panchang and choghadiya, and a countdown to the next festival. Works even without internet.'],
                ['bi-qr-code', 'Donations by UPI', 'Show a big UPI QR code so devotees can donate from their phone, with a scrolling line for announcements.'],
            ],
            'shot' => ['temples.jpg', 1280, 720, 'Darshan timings of a temple on a TV screen, with the current darshan highlighted', 'The darshan timings app on a TV: the darshan going on now is highlighted.', 'tv'],
            'apps' => ['Darshan timings', 'Live darshan', 'Panchang', 'Festivals', 'QR code', 'Ticker'],
            'faq' => [
                ['Can the TV show our own live camera?', 'Yes. Add the live stream link of your camera or streaming service and push it to the screens you choose. CCTV cameras (Dahua / CP Plus) can be shown too.'],
                ['Can the screens show Gujarati and Hindi?', 'Yes. Gujarati and Hindi fonts are built in, so the timings and notices look right on every TV.'],
                ['What happens on festival days?', 'Make a separate set of timings or content for the festival and schedule it for that date. The normal timings come back by themselves the next day.'],
            ],
        ],
        'restaurants' => [
            'icon' => 'bi-cup-hot', 'color' => 'c-red', 'name' => 'Restaurants & cafés',
            'title' => 'Digital menu boards for restaurants and cafés',
            'description' => 'Show your menu with prices and veg / non-veg marks on the TV. Breakfast, lunch and dinner menus change by themselves and a dish is marked sold out in one tap.',
            'h1' => 'Digital menu board for your restaurant or café',
            'lead' => 'Show your menu with veg and non-veg marks and prices on the TV. Breakfast, lunch and dinner menus change by themselves, and a dish can be marked sold out in one tap.',
            'features' => [
                ['bi-journal-text', 'Menu board', 'Categories, prices, photos and veg / non-veg marks. Change a price once and every TV shows it.'],
                ['bi-sun', 'Menus by time of day', 'Breakfast, lunch and dinner menus switch automatically at the times you set.'],
                ['bi-x-octagon', 'Sold out in one tap', 'Mark a dish sold out from your phone; the TV strikes it through or hides it.'],
                ['bi-percent', 'Offers and reviews', 'Today\'s special and combo offers with a countdown, your Google reviews and a payment QR code.'],
            ],
            'shot' => ['restaurants.jpg', 1280, 720, 'Restaurant menu with prices and veg and non-veg marks on a TV screen', 'The menu board app on a TV, with veg and non-veg marks.', 'tv'],
            'apps' => ['Menu board', 'Offers', 'Google reviews', 'QR code', 'Ticker'],
            'faq' => [
                ['Do I need to type the menu again for each TV?', 'No. You keep one menu; every TV that shows the menu board updates by itself.'],
                ['Can I show photos of the dishes?', 'Yes. Add a photo to a dish and choose a layout with pictures.'],
                ['Which TV do I need?', 'Any Android TV, Fire TV Stick or Android box. A normal TV with HDMI works with a low-cost Android box.'],
            ],
        ],
        'clinics' => [
            'icon' => 'bi-hospital', 'color' => 'c-teal', 'name' => 'Hospitals & clinics',
            'title' => 'Token display and patient queue system for clinics and hospitals',
            'description' => 'Show token numbers on the TV with a chime and a spoken call. Each doctor calls the next patient in one tap, and patients can take a token on their phone.',
            'h1' => 'Token display and queue system for clinics and hospitals',
            'lead' => 'Patients see their token number on the TV with a chime and a spoken call. Each doctor or counter calls the next patient with one tap, and patients can take a token on their phone by scanning a QR code.',
            'features' => [
                ['bi-123', 'Token queue', 'Each doctor or counter has its own box with the current token in big numbers, and the last called numbers next to it.'],
                ['bi-megaphone', 'Chime and voice call', 'A chime and a spoken announcement of the token number when it is called.'],
                ['bi-phone', 'Token on the phone', 'Patients scan the QR code on the screen to take a token and see how many people are ahead of them.'],
                ['bi-exclamation-triangle', 'Health videos and emergency alarm', 'Play health awareness videos in the waiting area, and send an emergency message with a siren to all screens.'],
            ],
            'shot' => ['clinics.jpg', 1280, 720, 'Token numbers of a clinic for each doctor on a TV screen', 'The token queue app on a TV: the current token of each doctor.', 'tv'],
            'apps' => ['Token queue', 'Timetable', 'Videos', 'Emergency alarm', 'Ticker'],
            'faq' => [
                ['How does the doctor call the next patient?', 'From the counter page on a phone or computer: tap Next and the TV shows and announces the number.'],
                ['Can we have separate queues, like OPD and lab?', 'Yes. Make one service per queue, each with its own letter (A, L …) and its own counters.'],
                ['Do the token numbers start again every day?', 'Yes. The numbers start again every day, and you can also reset a queue at any time.'],
            ],
        ],
        'schools' => [
            'icon' => 'bi-mortarboard', 'color' => 'c-blue', 'name' => 'Schools & coaching classes',
            'title' => 'Digital notice board and timetables for schools and coaching classes',
            'description' => 'Show class timetables, batch schedules and notices on the TVs of your school or coaching class. New notices come with a chime; the bell and announcements play at set times.',
            'h1' => 'Timetables and notice board on your school TVs',
            'lead' => 'Show class timetables, batch schedules and notices on the TVs in your school or class. New notices come with a chime, and the school bell and spoken announcements play at the times you set.',
            'features' => [
                ['bi-calendar-week', 'Timetables', 'Today\'s classes or the whole week, with the teacher and the room. Classes that are over are hidden by themselves.'],
                ['bi-pin-angle', 'Notice board', 'Post a notice from your phone; the TVs show it with a chime.'],
                ['bi-balloon-heart', 'Birthdays and events', 'A birthday wall and photo albums of school events.'],
                ['bi-bell', 'Bell and announcements', 'The school bell and spoken announcements play on the TVs at the times you set.'],
            ],
            'shot' => ['schools.jpg', 1280, 720, 'Weekly class timetable of a school on a TV screen', 'The class timetable app on a TV, showing the whole week.', 'tv'],
            'apps' => ['Class timetable', 'Notice board', 'Birthday wall', 'Photo album', 'Ticker'],
            'faq' => [
                ['Can each class have its own screen?', 'Yes. Each TV can show different content, for example the timetable of its own class, and you can still send one notice to all screens at once.'],
                ['Who can post notices?', 'You decide. Give teachers or staff their own login with only the rights they need.'],
                ['Can the TVs switch off after school?', 'Yes. Set the on and off times and the screens switch off and on by themselves.'],
            ],
        ],
        'hotels' => [
            'icon' => 'bi-building', 'color' => 'c-violet', 'name' => 'Hotels',
            'title' => 'Hotel TV system: guest welcome, room service and requests',
            'description' => 'Welcome every guest by name on the room TV. Guests order room service, send requests and give feedback from their own phone by scanning a QR code.',
            'h1' => 'Hotel TV system with guest welcome and room service',
            'lead' => 'Welcome each guest by name on the room TV. Guests order room service, ask for housekeeping and give feedback from their own phone by scanning a QR code — no app to install.',
            'features' => [
                ['bi-person-badge', 'Welcome by name', 'At check-in the room TV greets the guest by name, in their language.'],
                ['bi-basket', 'Room service from the phone', 'Guests see your menu, order and send requests; your staff get an alert at once.'],
                ['bi-map', 'Local guide and hotel info', 'Restaurants, places to visit, Wi-Fi and hotel services on the TV and on the phone.'],
                ['bi-star', 'Check-out reminder and feedback', 'A reminder before check-out and a short feedback form. Connect your PMS for automatic check-in and check-out.'],
            ],
            'shot' => ['hotels.jpg', 780, 1560, 'Room service menu on a hotel guest\'s phone', 'The guest\'s phone: the room service menu, opened from the QR code in the room.', 'phone'],
            'apps' => ['Guest welcome', 'Room service', 'Requests', 'Feedback', 'Local guide'],
            'faq' => [
                ['Do guests need to install an app?', 'No. They scan the QR code in the room and the page opens in their phone browser, in English, Gujarati or Hindi.'],
                ['Does it work with our PMS?', 'Check-in and check-out can come from your PMS through the integration, or your reception does them in the panel with one click.'],
                ['Can we use it in the lobby and restaurant too?', 'Yes. The same panel runs the lobby, restaurant and banquet screens, with menus, offers and event welcome screens.'],
            ],
        ],
    ];

    public static function find(string $slug): ?array
    {
        return self::ALL[$slug] ?? null;
    }

    /** Absolute URL of an audience page (English without ?lang, like the home page). */
    public static function url(string $slug, string $lang = 'en'): string
    {
        return base_url('for/' . rawurlencode($slug) . ($lang !== 'en' ? '?lang=' . rawurlencode($lang) : ''));
    }

    /** Use-case name (home page card title) => slug, for the "see how it works" links on the home page. */
    public static function slugByName(string $name): ?string
    {
        foreach (self::ALL as $slug => $a) {
            if ($a['name'] === $name) {
                return $slug;
            }
        }
        return null;
    }
}
