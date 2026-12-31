<?php

namespace App\Enums;

/**
 * The main defect of an NG material, chosen by QC. One type per material: a second defect goes in the notes.
 * The order here is the order of the choices. Take a type off the list instead of renaming its value, because
 * saved inspections keep the value.
 */
enum QcDefectType: string
{
    case SIZE = 'size';
    case SURFACE = 'surface';
    case BENT = 'bent';
    case INTERNAL = 'internal';
    case HARDNESS_COMPOSITION = 'hardness_composition';
    case WRONG_GRADE = 'wrong_grade';
    case RUST = 'rust';
    case WRONG_LABEL = 'wrong_label';
    case TRANSIT_DAMAGE = 'transit_damage';
    /** Says nothing by itself, so it needs a note. */
    case OTHER = 'other';

    public function label(?string $locale = null): string
    {
        return __('qc.defect_types.'.$this->value, [], $locale);
    }

    /** Label of a stored value: null when nothing was recorded, the value itself when the type is no longer listed. */
    public static function labelFor(?string $value, ?string $locale = null): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return self::tryFrom($value)?->label($locale) ?? $value;
    }
}
