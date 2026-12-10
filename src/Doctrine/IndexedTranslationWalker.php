<?php

namespace Greendot\EshopBundle\Doctrine;

use Doctrine\ORM\Query\AST\FromClause;
use Doctrine\ORM\Query\AST\SubselectFromClause;
use Gedmo\Translatable\Query\TreeWalker\TranslationWalker;

/**
 * Gedmo's TranslationWalker, with the ext_translations joins made index-friendly. Use it wherever
 * the Gedmo walker would go (Query::HINT_CUSTOM_OUTPUT_WALKER).
 *
 * Gedmo joins `t.foreign_key = e.id`, comparing ext_translations.foreign_key (VARCHAR) to an INT id.
 * MySQL/MariaDB then compares both sides as numbers and can't use lookup_unique_idx
 * (foreign_key, locale, object_class, field). Each translated field becomes a full scan of
 * ext_translations, so a query that joins several translated fields takes hundreds of ms instead
 * of ~1 ms. Gedmo only casts on PostgreSQL (TranslationWalker::getCastedForeignKey(), which is
 * private), so the joins are rewritten here.
 *
 * The cast goes to ascii, not to the connection charset: an id has only digits, and ascii converts
 * to the column's charset instead of clashing with its collation.
 *
 * Gedmo marks the walker @final; extending it is the only way to fix the joins without forking it.
 * Drop this class once Gedmo casts on MySQL/MariaDB itself.
 */
// @phpstan-ignore class.extendsFinalByPhpDoc
class IndexedTranslationWalker extends TranslationWalker
{
    protected function doWalkFromClauseWithCompat(FromClause $fromClause): string
    {
        return self::castTranslationForeignKeys(parent::doWalkFromClauseWithCompat($fromClause));
    }

    protected function doWalkSubselectFromClauseWithCompat(SubselectFromClause $subselectFromClause): string
    {
        return self::castTranslationForeignKeys(parent::doWalkSubselectFromClauseWithCompat($subselectFromClause));
    }

    private static function castTranslationForeignKeys(string $sql): string
    {
        $cast = preg_replace('/(\b\w+\.foreign_key = )(\w+\.\w+)\b(?!\()/', '$1CAST($2 AS CHAR CHARACTER SET ascii)', $sql);
        if ($cast === null) {
            throw new \RuntimeException('Casting ext_translations foreign keys failed: ' . preg_last_error_msg());
        }

        return $cast;
    }
}
