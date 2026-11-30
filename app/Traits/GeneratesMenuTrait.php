<?php

namespace App\Traits;

trait GeneratesMenuTrait
{
    public function generateMenu($key, $user, int|string|null $companyId = null)
    {
        $menu = [];
        $items = config("crater.{$key}", []);

        if (! is_array($items)) {
            return $menu;
        }

        foreach ($items as $data) {
            if ($user->checkAccess($data, $companyId)) {
                $menu[] = [
                    'title' => $data['title'],
                    'link' => $data['link'],
                    'icon' => $data['icon'],
                    'name' => $data['name'],
                    'group' => $data['group'],
                ];
            }
        }

        return $menu;
    }
}
