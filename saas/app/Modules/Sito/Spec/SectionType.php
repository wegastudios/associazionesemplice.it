<?php

declare(strict_types=1);

namespace App\Modules\Sito\Spec;

/**
 * Catalogo delle sezioni: l'AI può scegliere solo tra queste, con questi campi (saas/docs/SITI.md §3).
 * Le sezioni che leggono dati del gestionale (eventi, corsi, orari…) si aggiungono nella tappa successiva.
 */
enum SectionType: string
{
    case Hero = 'hero';
    case About = 'about';
    case TextImage = 'text_image';
    case Numbers = 'numbers';
    case Quote = 'quote';
    case Faq = 'faq';
    case Gallery = 'gallery';
    case Contact = 'contact';
    case Support = 'support';
    case Community = 'community';
    case Events = 'events';
    case Courses = 'courses';
    case Hours = 'hours';
    case Places = 'places';
    case Documents = 'documents';
    case Join = 'join';
    case Sponsors = 'sponsors';
    case Cta = 'cta';
    case Transparency = 'transparency';

    /** Quante varianti grafiche ha (1..n). */
    public function variants(): int
    {
        return match ($this) {
            self::Hero, self::TextImage => 3,
            default => 2,
        };
    }

    /** @return array<string, Field> */
    public function fields(): array
    {
        return match ($this) {
            self::Hero => [
                'title' => Field::text(120, true), 'subtitle' => Field::long(300), 'image' => Field::image(),
                'cta_label' => Field::text(30), 'cta_link' => Field::link(),
            ],
            self::About => ['title' => Field::text(100, true), 'body' => Field::long(3000, true), 'image' => Field::image()],
            self::TextImage => ['title' => Field::text(100), 'body' => Field::long(2000, true), 'image' => Field::image(true)],
            self::Numbers => [
                'title' => Field::text(100),
                'items' => Field::items(6, ['value' => Field::text(12, true), 'label' => Field::text(40, true)], true),
            ],
            self::Quote => ['text' => Field::long(400, true), 'author' => Field::text(80)],
            self::Faq => [
                'title' => Field::text(100),
                'items' => Field::items(20, ['question' => Field::text(160, true), 'answer' => Field::long(1000, true)], true),
            ],
            self::Gallery => [
                'title' => Field::text(100),
                'items' => Field::items(24, ['image' => Field::image(true), 'caption' => Field::text(120)], true),
            ],
            self::Contact => ['title' => Field::text(100), 'body' => Field::long(600), 'hours' => Field::text(200)],
            self::Support => [
                'title' => Field::text(100, true), 'body' => Field::long(1200), 'five_per_thousand' => Field::flag(),
                'donate_link' => Field::link(),
            ],
            self::Community => [
                'title' => Field::text(100), 'body' => Field::long(600),
                'items' => Field::items(8, [
                    'kind' => Field::choice(['whatsapp', 'telegram', 'newsletter', 'instagram', 'facebook', 'youtube', 'other'], true),
                    'label' => Field::text(40, true), 'link' => Field::link(true),
                ]),
            ],
            self::Events => ['title' => Field::text(100), 'intro' => Field::long(600), 'limit' => Field::choice(['3', '6', '9', '12'])],
            self::Courses => ['title' => Field::text(100), 'intro' => Field::long(600), 'show_prices' => Field::flag()],
            self::Hours => [
                'title' => Field::text(100),
                'items' => Field::items(14, ['label' => Field::text(60, true), 'hours' => Field::text(120, true)], true),
            ],
            self::Places => [
                'title' => Field::text(100), 'body' => Field::long(600),
                'items' => Field::items(12, [
                    'name' => Field::text(100, true), 'address' => Field::text(200), 'capacity' => Field::text(40),
                    'description' => Field::long(600), 'image' => Field::image(),
                ], true),
            ],
            self::Documents => [
                'title' => Field::text(100), 'body' => Field::long(600),
                'items' => Field::items(30, ['title' => Field::text(120, true), 'description' => Field::text(200), 'link' => Field::link(true)], true),
            ],
            self::Join => ['title' => Field::text(100, true), 'body' => Field::long(1000), 'label' => Field::text(30)],
            self::Sponsors => [
                'title' => Field::text(100),
                'items' => Field::items(24, ['name' => Field::text(100, true), 'link' => Field::link(), 'logo' => Field::image()], true),
            ],
            self::Cta => ['title' => Field::text(100, true), 'body' => Field::long(400), 'label' => Field::text(30, true), 'link' => Field::link(true)],
            self::Transparency => [
                'title' => Field::text(100), 'body' => Field::long(600),
                'items' => Field::items(40, [
                    'grantor' => Field::text(120, true), 'amount' => Field::text(40, true), 'date' => Field::text(40),
                    'purpose' => Field::text(200),
                ], true),
            ],
        };
    }
}
