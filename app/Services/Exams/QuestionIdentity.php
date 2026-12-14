<?php

namespace App\Services\Exams;

final class QuestionIdentity
{
    public static function fromText(string $text): string
    {
        $text = html_entity_decode(strip_tags(preg_replace('/<\/?(?:p|div|br|li)\b[^>]*>/iu', ' ', $text)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if (class_exists(\Normalizer::class)) {
            $text = \Normalizer::normalize($text, \Normalizer::FORM_KC) ?: $text;
        }

        return hash('sha256', mb_strtolower(trim(preg_replace('/[\s\p{Z}]+/u', ' ', $text)), 'UTF-8'));
    }
}
