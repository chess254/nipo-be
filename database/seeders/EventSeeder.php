<?php

namespace Database\Seeders;

use App\Models\Event;
use Illuminate\Database\Seeder;

class EventSeeder extends Seeder
{
    public function run(): void
    {
        $catalog = [
            [
                'title' => 'Amapiano Sundowner',
                'city' => 'Nairobi',
                'neighborhood' => 'Westlands',
                'genre' => 'Music',
                'description' => 'Golden-hour amapiano on a private Westlands rooftop. Log drum on the main stage, a silent disco deck upstairs, and the city\'s best sundowners as the sun drops behind the skyline. Dance floor opens at 5 PM — stay for the after-hours set.',
                'venue' => 'The Sundowner Deck',
                'address' => 'Westlands, Nairobi — entrance via Woodvale Grove',
                'doors_open' => '4:00 PM',
                'age_limit' => '18+ after 9 PM',
                'lineup' => ['DJ Kahu (Warm-up Set)', 'Mpfum manifesto Live', 'DJ Maphorisa B2B', 'Silent Disco All Night'],
                'theme' => 'pattern-coral',
                'tag' => 'Selling Fast',
                'verified' => true,
                'currency' => 'KES',
                'starts_at' => '2027-01-30 16:00:00',
                'tiers' => [
                    ['name' => 'Early Bird', 'price' => 2500, 'perks' => ['Rooftop access', 'Welcome drink', 'Digital pass']],
                    ['name' => 'General Admission', 'price' => 3500, 'perks' => ['Rooftop access', '2 welcome drinks', 'Priority entry']],
                    ['name' => 'VIP Sundowner', 'price' => 8000, 'perks' => ['VIP mezzanine deck', 'Open bar till 8 PM', 'Dedicated host', 'Commemorative cup']],
                ],
            ],
            [
                'title' => 'Kololo Rooftop Jazz',
                'city' => 'Kampala',
                'neighborhood' => 'Kololo',
                'genre' => 'Music',
                'description' => 'An intimate live jazz session above Kololo\'s treeline. A five-piece band plays soul, Afro-jazz and rare grooves while city lights flicker below. Seats are limited to 120 — book early.',
                'venue' => 'Kololo Heights Rooftop',
                'address' => 'Kololo Hill, Kampala — look for the brass door',
                'doors_open' => '6:30 PM',
                'age_limit' => 'All ages until 9 PM',
                'lineup' => ['The Kampala Jazz Collective', 'Sarah Nampiwo (vocals)', 'DJ Brian opening set'],
                'theme' => 'pattern-teal',
                'tag' => 'Live Band',
                'verified' => true,
                'currency' => 'UGX',
                'starts_at' => '2027-02-05 19:00:00',
                'tiers' => [
                    ['name' => 'General Admission', 'price' => 50000, 'perks' => ['Rooftop seating', 'Welcome drink', 'Digital pass']],
                    ['name' => 'Front Row', 'price' => 90000, 'perks' => ['Reserved front-row table', 'Bottle of prosecco', 'Meet & greet']],
                ],
            ],
            [
                'title' => 'Kigali Tech & Design Mixer',
                'city' => 'Kigali',
                'neighborhood' => 'Kisementi',
                'genre' => 'Tech',
                'description' => 'Kigali\'s sharpest evening for builders, designers and founders. Lightning talks over drinks, a demo wall, and curated intros that actually go somewhere. Dress code: smart casual.',
                'venue' => 'Kisementi Innovation Hub',
                'address' => 'KG 7 Ave, Kimenti — third floor, orange door',
                'doors_open' => '5:30 PM',
                'age_limit' => '21+',
                'lineup' => ['3 lightning talks (15 min each)', 'Live demo wall', 'Founders speed-intro round', 'DJ set by Niyo'],
                'theme' => 'pattern-brass',
                'tag' => 'VIP Lounge',
                'verified' => true,
                'currency' => 'RWF',
                'starts_at' => '2027-02-11 17:30:00',
                'tiers' => [
                    ['name' => 'General Admission', 'price' => 15000, 'perks' => ['Mixer access', '2 drinks', 'Name badge']],
                    ['name' => 'VIP Lounge', 'price' => 40000, 'perks' => ['Lounge zone access', 'Open bar till 10 PM', 'Speaker dinner invite']],
                ],
            ],
            [
                'title' => 'Diani Afro-House Weekend',
                'city' => 'Mombasa',
                'neighborhood' => 'Diani Beach',
                'genre' => 'Festivals',
                'description' => 'Two days of afro-house on Diani\'s white sand. Sunset set Friday, full production Saturday with international headliners, and a beach cleanup brunch Sunday morning. Camping packages available on request.',
                'venue' => 'Diani Sands Amphitheatre',
                'address' => 'Diani Beach Road, Ukunda — beach entrance 4',
                'doors_open' => '5:30 PM',
                'age_limit' => '18+',
                'lineup' => ['Fri: Sunset selectors & local heat', 'Sat: 3 international headliners', 'Sun: Acoustic recovery session'],
                'theme' => 'pattern-coral',
                'tag' => '2-Day Pass',
                'verified' => true,
                'currency' => 'KES',
                'starts_at' => '2027-03-12 18:00:00',
                'sessions' => [
                    ['starts_at' => '2027-03-12 18:00:00', 'label' => 'Friday — Sunset Sessions'],
                    ['starts_at' => '2027-03-13 16:00:00', 'label' => 'Saturday — Main Stage'],
                    ['starts_at' => '2027-03-14 11:00:00', 'label' => 'Sunday — Acoustic Recovery'],
                ],
                'tiers' => [
                    ['name' => 'Friday Only', 'price' => 3000, 'session_index' => 0, 'perks' => ['Friday beach access', 'Re-entry wristband']],
                    ['name' => 'Saturday Only', 'price' => 4000, 'session_index' => 1, 'perks' => ['Saturday beach access', 'Re-entry wristband']],
                    ['name' => 'Weekend Pass', 'price' => 7000, 'perks' => ['All 3 days access', 'VIP viewing deck', 'Free water station']],
                    ['name' => 'Glamping Add-on', 'price' => 15000, 'perks' => ['Weekend Pass', 'Beachfront tent', 'Breakfast both days']],
                ],
            ],
            [
                'title' => 'Masaki Coastal Vibes',
                'city' => 'Dar es Salaam',
                'neighborhood' => 'Masaki',
                'genre' => 'Music',
                'description' => 'A barefoot Sunday session on Masaki\'s coast. Bongo flava meets deep house as the sun sinks into the Indian Ocean. Families welcome until 6 PM — after that it\'s strictly 18+.',
                'venue' => 'The Coast House Lawn',
                'address' => 'Masaki Peninsula, Dar es Salaam — gate code sent on pass',
                'doors_open' => '3:00 PM',
                'age_limit' => 'All ages till 6 PM',
                'lineup' => ['The Bahari Sound System', 'Zawadi Flava Collective', 'Acoustic sunset closer'],
                'theme' => 'pattern-teal',
                'tag' => 'Sunset',
                'verified' => true,
                'currency' => 'TZS',
                'starts_at' => '2027-02-14 15:00:00',
                'tiers' => [
                    ['name' => 'Lawn Pass', 'price' => 35000, 'perks' => ['Beach lawn access', 'Welcome drink']],
                    ['name' => 'Shade Tent', 'price' => 60000, 'perks' => ['Reserved shade tent', '2 drinks', 'Parking pass']],
                ],
            ],
            [
                'title' => 'Kilimani Acoustic Nights',
                'city' => 'Nairobi',
                'neighborhood' => 'Kilimani',
                'genre' => 'Music',
                'description' => 'Stripped-back acoustic sessions in a Kilimani courtyard. Singer-songwriters, one mic, zero production — the kind of night where the songs do the talking. Early bird pricing ends Friday.',
                'venue' => 'Kilimani Courtyard',
                'address' => 'Kilimani Road, Nairobi — ring the green gate',
                'doors_open' => '7:00 PM',
                'age_limit' => 'All ages',
                'lineup' => ['Nia Wanjiru', 'The Low End Trio', 'Open mic final slot'],
                'theme' => 'pattern-teal',
                'tag' => 'Early Bird',
                'verified' => false,
                'currency' => 'KES',
                'starts_at' => '2027-02-27 19:30:00',
                'tiers' => [
                    ['name' => 'Early Bird', 'price' => 1500, 'perks' => ['Courtyard access', 'Digital pass']],
                    ['name' => 'General Admission', 'price' => 2500, 'perks' => ['Courtyard access', 'Drink token']],
                ],
            ],
        ];

        foreach ($catalog as $i => $data) {
            $tiers = $data['tiers'];
            $sessions = $data['sessions'] ?? null;
            unset($data['tiers'], $data['sessions']);

            $event = Event::create($data);

            // Every event gets at least one session — explicit multi-day
            // sessions when provided, otherwise one mirroring starts_at.
            $created = $sessions
                ? collect($sessions)->values()->map(fn ($s, $j) => $event->sessions()->create([
                    ...$s, 'sort_order' => $j,
                ]))
                : collect([$event->sessions()->create([
                    'starts_at' => $data['starts_at'], 'label' => 'All days', 'sort_order' => 0,
                ])]);

            foreach ($tiers as $j => $tier) {
                $sessionIndex = $tier['session_index'] ?? null;
                unset($tier['session_index']);
                $event->tiers()->create([
                    ...$tier,
                    'session_id' => $sessionIndex !== null ? $created->get($sessionIndex)->id : null,
                    'sort_order' => $j,
                ]);
            }
        }
    }
}
