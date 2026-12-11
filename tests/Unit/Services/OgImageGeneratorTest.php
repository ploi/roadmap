<?php

use App\Settings\ColorSettings;
use App\Services\OgImageGenerator;
use Illuminate\Support\Facades\Storage;

it('can generate a simple og image', function () {
    $filename = md5(time()) . '.jpg';

    $generated = OgImageGenerator::make('Hi!')
                                 ->withSubject('A subject')
                                 ->withFilename($filename)
                                 ->generate();

    expect($generated->exists())->toBeTrue();

    Storage::disk('public')->assertExists("og-{$filename}")->delete("og-{$filename}");
});

it('draws the polygon decoration in the lightest brand colour in the bottom right corner', function () {
    app(ColorSettings::class)->primary = '#2563eb';
    app(ColorSettings::class)->save();

    $generated = OgImageGenerator::make('Dark mode')
                                 ->withPolygonDecoration()
                                 ->withFilename('polygon-decoration.jpg')
                                 ->generate();

    $image = imagecreatefromjpeg($generated->getStoragePath());
    Storage::disk('public')->delete('og-polygon-decoration.jpg');

    expect(imagecolorsforindex($image, imagecolorat($image, 1190, 620)))
        ->red->toBeBetween(228, 238)
        ->green->toBeBetween(234, 244)
        ->blue->toBeBetween(248, 255);

    expect(imagecolorsforindex($image, imagecolorat($image, 1190, 100)))
        ->toMatchArray(['red' => 255, 'green' => 255, 'blue' => 255]);
});

it('draws every line of a wrapped description below the title', function () {
    $generated = OgImageGenerator::make('Dark mode')
                                 ->withDescription('Let people switch the whole dashboard to a dark theme from their profile settings.')
                                 ->withFilename('wrapped-description.jpg')
                                 ->generate();

    $image = imagecreatefromjpeg($generated->getStoragePath());
    Storage::disk('public')->delete('og-wrapped-description.jpg');

    $darkPixelsBelowFirstDescriptionLine = 0;

    for ($x = 75; $x < 700; $x++) {
        for ($y = 340; $y < 395; $y++) {
            if ((imagecolorat($image, $x, $y) & 0xFF) < 100) {
                $darkPixelsBelowFirstDescriptionLine++;
            }
        }
    }

    expect($darkPixelsBelowFirstDescriptionLine)->toBeGreaterThan(1000);
});
