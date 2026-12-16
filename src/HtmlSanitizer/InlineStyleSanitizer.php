<?php

namespace App\HtmlSanitizer;

use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;
use Symfony\Component\HtmlSanitizer\Visitor\AttributeSanitizer\AttributeSanitizerInterface;

/**
 * Conserve uniquement les styles inline produits par l'éditeur CKEditor
 * (taille, police, couleur du texte, couleur de fond, soulignement et barré) sur les balises <span>.
 *
 * Toute autre propriété CSS, ou toute valeur qui ne correspond pas au format attendu
 * (url(), expression(), var(), échappements...), est supprimée.
 */
class InlineStyleSanitizer implements AttributeSanitizerInterface
{
    private const COLOR_PATTERN = '/^(#[0-9a-f]{3,8}|(rgb|rgba|hsl|hsla)\([\d.%\s,\/]+\)|[a-z]+)$/i';

    private const FONT_SIZE_KEYWORD_PATTERN = '/^((xx?-)?(small|large)|medium|smaller|larger)$/i';

    private const FONT_SIZE_LENGTH_PATTERN = '/^(\d{1,3}(\.\d+)?|\.\d+)(px|pt|em|rem|%)$/i';

    /** Taille maximale acceptée par unité, pour éviter un texte démesuré. */
    private const FONT_SIZE_MAX_BY_UNIT = [
        'px' => 200,
        'pt' => 150,
        'em' => 12,
        'rem' => 12,
        '%' => 1200,
    ];

    private const ALLOWED_PROPERTIES = [
        'font-family' => '/^[a-z0-9 ,\'"\-]+$/i',
        'color' => self::COLOR_PATTERN,
        'background-color' => self::COLOR_PATTERN,
        'text-decoration' => '/^(underline|line-through)( (underline|line-through))?$/i',
    ];

    public function getSupportedElements(): ?array
    {
        return ['span'];
    }

    public function getSupportedAttributes(): ?array
    {
        return ['style'];
    }

    public function sanitizeAttribute(string $element, string $attribute, string $value, HtmlSanitizerConfig $config): ?string
    {
        $declarations = [];

        foreach (explode(';', $value) as $declaration) {
            if (!str_contains($declaration, ':')) {
                continue;
            }

            [$property, $propertyValue] = array_map('trim', explode(':', $declaration, 2));
            $property = strtolower($property);

            if (!$this->isAllowed($property, $propertyValue)) {
                continue;
            }

            $declarations[] = $property . ':' . $propertyValue . ';';
        }

        return [] === $declarations ? null : implode('', $declarations);
    }

    private function isAllowed(string $property, string $value): bool
    {
        if ('font-size' === $property) {
            return $this->isAllowedFontSize($value);
        }

        $pattern = self::ALLOWED_PROPERTIES[$property] ?? null;

        return null !== $pattern && 1 === preg_match($pattern, $value);
    }

    private function isAllowedFontSize(string $value): bool
    {
        if (1 === preg_match(self::FONT_SIZE_KEYWORD_PATTERN, $value)) {
            return true;
        }

        if (1 !== preg_match(self::FONT_SIZE_LENGTH_PATTERN, $value, $matches)) {
            return false;
        }

        $size = (float) $matches[1];
        $unit = strtolower($matches[3]);

        return $size > 0 && $size <= self::FONT_SIZE_MAX_BY_UNIT[$unit];
    }
}
