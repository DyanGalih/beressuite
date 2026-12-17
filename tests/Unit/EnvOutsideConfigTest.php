<?php

use Illuminate\Support\Facades\File;

test('no env() calls remain outside config files', function () {
    $violations = collect(File::allFiles(app_path()))
        ->merge(File::allFiles(database_path()))
        ->filter(fn ($file) => $file->getExtension() === 'php')
        ->flatMap(function ($file) {
            preg_match_all('/\benv\s*\(\s*[\'"]/', $file->getContents(), $matches, PREG_OFFSET_CAPTURE);

            return collect($matches[0])->map(function (array $match) use ($file) {
                $line = substr_count(mb_strcut($file->getContents(), 0, $match[1]), "\n") + 1;

                return $file->getRelativePathname().':'.$line;
            });
        })
        ->values();

    expect($violations->all())->toBeEmpty('env() calls outside config/: '.$violations->implode(', '));
});
