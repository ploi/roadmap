<?php

namespace App\Services;

use Illuminate\Support\Str;
use App\Settings\ColorSettings;
use Intervention\Image\ImageManager;
use Intervention\Image\Typography\FontFactory;
use Intervention\Image\Interfaces\ImageInterface;
use Intervention\Image\Geometry\Factories\PolygonFactory;

class OgImageGenerator
{
    private string  $title;
    private ?string $subject     = null;
    private ?string $description = null;

    private ?string $filename     = null;
    private ?string $templateFile = null;

    private bool   $polygonEnabled = false;
    private ?array $polygonPoints  = null;

    public static function make(string $title): self
    {
        return new self($title);
    }

    private function __construct(string $title)
    {
        $this->title = $title;
    }

    public function withSubject(string|null $subject): self
    {
        $this->subject = $subject;

        return $this;
    }

    public function withDescription(string|null $description): self
    {
        $this->description = $description;

        return $this;
    }

    public function withTemplateFile(string $templateFile): self
    {
        $this->templateFile = $templateFile;

        return $this;
    }

    public function withFilename(?string $filename): self
    {
        $this->filename = $filename;

        return $this;
    }

    public function withPolygonDecoration(?array $points = null): static
    {
        $this->polygonEnabled = true;
        $this->polygonPoints  = $points;

        return $this;
    }

    public function getFilename(): string
    {
        if (
            $this->filename &&
            $this->filename !== 'og.jpg' &&
            !Str::startsWith($this->filename, 'og-')
        ) {
            $this->filename = 'og-' . $this->filename;
        }

        return $this->filename ?? 'og-' . md5(time()) . '.jpg';
    }

    public function generate(): OgImage
    {
        $generated = new OgImage($this->getFilename());

        if ($generated->exists()) {
            return $generated;
        }

        $image = $this->templateFile
            ? ImageManager::gd()->read($this->templateFile)
            : ImageManager::gd()->create(1200, 627)->fill('#ffffff');

        $y = 270;

        if (str_word_count($this->title) > 9) {
            $y = 240;
        }

        $brandingColors = $this->getBrandingColors();

        if ($this->subject) {
            $this->drawText($image, wordwrap($this->subject, 22, PHP_EOL), 78, $y - 65, 'Lexend-Bold.ttf', 25, $brandingColors->shades['brand-500']);
        }

        $this->drawText($image, Str::limit($this->title, 28), 75, $y, 'Lexend-Bold.ttf', 60, '#000');

        if ($this->description) {
            $this->drawText($image, wordwrap($this->description, 35, PHP_EOL), 75, $y + 60, 'Lexend-SemiBold.ttf', 30, '#000');
        }

        if ($this->polygonEnabled) {
            $bottomRightTriangle = [1200, 200, 1200, 630, 825, 630];
            $polygonPoints       = $this->polygonPoints ?? $bottomRightTriangle;

            $image->drawPolygon(static function (PolygonFactory $polygon) use ($polygonPoints, $brandingColors) {
                foreach (array_chunk($polygonPoints, 2) as [$x, $y]) {
                    $polygon->point($x, $y);
                }

                $polygon->background($brandingColors->shades['brand-100']);
            });
        }

        $image->save($generated->getStoragePath(), quality: 90);

        return $generated;
    }

    /**
     * Draws each line on its own baseline, spaced like the GD line breaks the
     * images were drawn with before, because Intervention Image aligns a text
     * block by its bottom edge and would grow it upwards over the title.
     */
    protected function drawText(ImageInterface $image, string $text, int $x, int $baseline, string $fontFile, int $size, string $color): void
    {
        $lineSpacing = $size * 1.05;

        foreach (explode(PHP_EOL, $text) as $lineNumber => $line) {
            $image->text($line, $x, $baseline + (int) round($lineNumber * $lineSpacing), static function (FontFactory $font) use ($fontFile, $size, $color) {
                $font->file(public_path("fonts/{$fontFile}"));
                $font->size($size);
                $font->color($color);
            });
        }
    }

    protected function getBrandingColors(): Tailwind
    {
        return new Tailwind('brand', app(ColorSettings::class)->primary);
    }
}
