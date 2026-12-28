<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Wp\Writer;

use IdempotentImporter\Mapping\Desired;
use IdempotentImporter\Mapping\Values;
use IdempotentImporter\Model\Kind;
use IdempotentImporter\Store\Link;
use IdempotentImporter\Support\Read;
use IdempotentImporter\Wp\Companion\Polylang;
use IdempotentImporter\Wp\Meta\MetaSync;
use IdempotentImporter\Wp\Meta\WpMeta;
use IdempotentImporter\Wp\Retirement;
use IdempotentImporter\Wp\Seo;
use IdempotentImporter\Wp\Terms;
use WP_Term;

/**
 * A category in another language (Mapping/TranslationContract) → a product category of its own with the original's image,
 * linked to it through wp-woo-polylang. Terms have no trash, so a retired one stays and is marked.
 */
final class CollectionTranslationWriter implements Writer
{
    private const TAXONOMY = 'product_cat';
    private const CONSUMED = ['of', 'from', 'name', 'slug', 'description_html', 'seo', 'options', 'revision'];

    public function __construct(private readonly Targets $targets) {}

    #[\Override]
    public function kind(): Kind
    {
        return Kind::CollectionTranslation;
    }

    #[\Override]
    public function write(Desired $desired, ?Link $existing): int
    {
        $f = Values::of($desired);
        [$from, $language] = Polylang::languages($f);
        $original = $this->targets->require(Kind::Collection, $f->string('of'));
        $id = Terms::upsert(self::TAXONOMY, $existing?->targetId, $f->string('name'), $f->string('slug'), $this->targets->html->prepare($f->string('description_html')));
        $meta = WpMeta::term($id);
        $image = Read::int(WpMeta::term($original)->get(TermWriter::THUMBNAIL_META));
        MetaSync::fields($meta, [TermWriter::THUMBNAIL_META => $image === 0 ? null : (string) $image]);
        MetaSync::mirror($meta, $desired->gid, $f, self::CONSUMED);
        Seo::writeTerm($meta, $id, self::TAXONOMY, $f->seo());
        Polylang::linkTerm($original, $from, $id, $language);

        return $id;
    }

    #[\Override]
    public function exists(int $targetId): bool
    {
        return get_term($targetId, self::TAXONOMY) instanceof WP_Term;
    }

    #[\Override]
    public function retire(Link $link): void
    {
        Retirement::mark(WpMeta::term($link->targetId));
    }
}
