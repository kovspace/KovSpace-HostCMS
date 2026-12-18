<?php

defined('HOSTCMS') || exit('HostCMS: access denied.');

class KovSpace_ShopItem
{
    /** @var array<string, Property_Model[]> */
    private static array $propertiesByTagCache = [];

    /** @var array<int, Property_Model[]> shop_id => properties */
    private static array $shopPropertiesCache = [];

    /** @var array<string, mixed> itemId:tag => value */
    private static array $propertyValueCache = [];

    /** @var array<int, array> itemId => propertyCollection */
    private static array $propertyCollectionCache = [];

    /** @var array<int, Shop_Group_Model|null> by shop_group_id */
    private static array $topGroupCache = [];

    /** @var array<int, Shop_Group_Model|null> by shop_item_id (after shortcut/mod resolve) */
    private static array $topGroupByItemCache = [];

    /** @var array<int, string|null> property_dir_id => name */
    private static array $propertyDirNameCache = [];

    private const RESTS_CHUNK = 800;

    /**
     * Получение полного имени товара с учетом модификации
     */
    public static function getFullName(Shop_Item_Model $oShop_Item): string
    {
        $sep = ' :: ';
        return $oShop_Item->modification_id
            ? $oShop_Item->Modification->name . $sep . $oShop_Item->name
            : $oShop_Item->name;
    }

    /**
     * Верхняя (корневая) группа каталога для товара
     */
    public static function topGroup(Shop_Item_Model $oShop_Item): ?Shop_Group_Model
    {
        $sourceItemId = (int)$oShop_Item->id;
        if (array_key_exists($sourceItemId, self::$topGroupByItemCache)) {
            return self::$topGroupByItemCache[$sourceItemId];
        }

        if ($oShop_Item->shortcut_id) {
            $oShop_Item = $oShop_Item->Shop_Item;
        }
        if ($oShop_Item->modification_id) {
            $oShop_Item = $oShop_Item->Modification;
        }

        $groupId = (int)$oShop_Item->shop_group_id;
        if (array_key_exists($groupId, self::$topGroupCache)) {
            return self::$topGroupByItemCache[$sourceItemId] = self::$topGroupCache[$groupId];
        }

        $oGroup = $oShop_Item->Shop_Group;
        if (is_null($oGroup->id)) {
            return self::$topGroupByItemCache[$sourceItemId] = self::$topGroupCache[$groupId] = null;
        }

        $visitedGroupIds = [(int)$oGroup->id];
        $guard = 0;
        while ($oGroup->parent_id && $guard++ < 20) {
            $oParent = $oGroup->getParent();
            if (!$oParent || is_null($oParent->id)) {
                break;
            }
            $oGroup = $oParent;
            $visitedGroupIds[] = (int)$oGroup->id;
        }

        foreach ($visitedGroupIds as $visitedId) {
            self::$topGroupCache[$visitedId] = $oGroup;
        }
        self::$topGroupCache[$groupId] = $oGroup;

        return self::$topGroupByItemCache[$sourceItemId] = $oGroup;
    }

    /**
     * Остатки пачкой: shop_item_id => sum(count)
     * @param Shop_Item_Model[] $aShop_Items
     * @return array<int, float>
     */
    public static function getRestsMap(array $aShop_Items): array
    {
        $ids = [];
        foreach ($aShop_Items as $oShop_Item) {
            $ids[] = (int)($oShop_Item->shortcut_id ?: $oShop_Item->id);
        }
        $ids = array_values(array_unique(array_filter($ids)));
        if (!$ids) {
            return [];
        }

        $map = array_fill_keys($ids, 0.0);
        foreach (array_chunk($ids, self::RESTS_CHUNK) as $chunk) {
            $rows = Core_QueryBuilder::select(
                    'shop_warehouse_items.shop_item_id',
                    array('SUM(shop_warehouse_items.count)', 'count')
                )
                ->from('shop_warehouse_items')
                ->join('shop_warehouses', 'shop_warehouses.id', '=', 'shop_warehouse_items.shop_warehouse_id')
                ->where('shop_warehouse_items.shop_item_id', 'in', $chunk)
                ->where('shop_warehouses.active', '=', 1)
                ->where('shop_warehouses.deleted', '=', 0)
                ->groupBy('shop_warehouse_items.shop_item_id')
                ->execute()
                ->asAssoc()
                ->result();

            foreach ($rows as $row) {
                $map[(int)$row['shop_item_id']] = (float)$row['count'];
            }
        }

        return $map;
    }

    /**
     * Прогреть кэш getRest() у товаров из карты остатков
     * @param Shop_Item_Model[] $aShop_Items
     * @param array<int, float> $restsMap
     */
    public static function applyRestsMap(array $aShop_Items, array $restsMap): void
    {
        foreach ($aShop_Items as $oShop_Item) {
            $id = (int)($oShop_Item->shortcut_id ?: $oShop_Item->id);
            $rest = $restsMap[$id] ?? 0.0;
            // PHP 8.1+: Reflection видит protected без setAccessible(); в 8.5 setAccessible() deprecated
            (new ReflectionProperty($oShop_Item, '_rest'))->setValue($oShop_Item, $rest);
        }
    }

    /**
     * Предзагрузка значений свойств по тегам для списка товаров (один запрос на тип)
     * @param Shop_Item_Model[] $aShop_Items
     * @param string[] $tags
     */
    public static function preloadPropertyTags(array $aShop_Items, array $tags): void
    {
        if (!$aShop_Items || !$tags) {
            return;
        }

        $itemIds = [];
        foreach ($aShop_Items as $oShop_Item) {
            $itemIds[] = (int)$oShop_Item->id;
        }
        $itemIds = array_values(array_unique($itemIds));
        $oSample = $aShop_Items[0];

        $propIdToTag = [];
        $byType = [];
        foreach ($tags as $tag) {
            $aProperties = self::getPropertiesByTag($oSample, $tag);
            if (!$aProperties) {
                foreach ($itemIds as $itemId) {
                    self::$propertyValueCache[$itemId . ':' . $tag] = null;
                }
                continue;
            }
            $oProperty = $aProperties[0];
            $propIdToTag[(int)$oProperty->id] = $tag;
            $byType[(int)$oProperty->type][(int)$oProperty->id] = $tag;
        }

        foreach ($byType as $type => $idToTag) {
            $Property_Controller_Value = Property_Controller_Value::factory($type);
            $modelName = $Property_Controller_Value->getModelName();
            foreach (array_chunk($itemIds, self::RESTS_CHUNK) as $chunk) {
                $oValues = Core_Entity::factory($modelName);
                $oValues->queryBuilder()
                    ->where('property_id', 'in', array_keys($idToTag))
                    ->where('entity_id', 'in', $chunk);

                foreach ($oValues->findAll(FALSE) as $oValue) {
                    $tag = $idToTag[(int)$oValue->property_id] ?? null;
                    if ($tag === null) {
                        continue;
                    }
                    $key = (int)$oValue->entity_id . ':' . $tag;
                    if (array_key_exists($key, self::$propertyValueCache)) {
                        continue;
                    }
                    self::$propertyValueCache[$key] = $oValue->value;
                }
            }

            foreach ($itemIds as $itemId) {
                foreach ($idToTag as $tag) {
                    $key = $itemId . ':' . $tag;
                    if (!array_key_exists($key, self::$propertyValueCache)) {
                        self::$propertyValueCache[$key] = null;
                    }
                }
            }
        }
    }

    /**
     * Список свойств магазина (кэш на запрос)
     * @return Property_Model[]
     */
    private static function getShopProperties(int $shopId): array
    {
        if (array_key_exists($shopId, self::$shopPropertiesCache)) {
            return self::$shopPropertiesCache[$shopId];
        }

        $linkedObject = Core_Entity::factory('Shop_Item_Property_List', $shopId);
        return self::$shopPropertiesCache[$shopId] = $linkedObject->Properties->findAll();
    }

    private static function propertyDirName(int $dirId): string
    {
        if (array_key_exists($dirId, self::$propertyDirNameCache)) {
            return self::$propertyDirNameCache[$dirId] ?? '';
        }

        if ($dirId <= 0) {
            return self::$propertyDirNameCache[$dirId] = '';
        }

        $oDir = Core_Entity::factory('Property_Dir', $dirId);
        return self::$propertyDirNameCache[$dirId] = $oDir->name ?? '';
    }

    /**
     * Получение относительной ссылки на товар
     */
    public static function getRelativeUrl(Shop_Item_Model $oShop_Item): string
    {
        return $oShop_Item->Shop->Structure->getPath() . $oShop_Item->getPath();
    }


    /**
     * Получение абсолютной ссылки на товар
     */
    public static function getAbsoluteUrl(Shop_Item_Model $oShop_Item): string
    {
        $href = self::getRelativeUrl($oShop_Item);
        $oSite = $oShop_Item->Shop->Site;
        return 'https://' . $oSite->name . $href;
    }

    /**
     * Получение превью товара
     */
    public static function getImageSmall(Shop_Item_Model $oShop_Item): string
    {
        if ($oShop_Item->modification_id) {
            $oShop_Item = $oShop_Item->Modification;
        }
        return $oShop_Item->image_small
            ? $oShop_Item->getItemHref() . $oShop_Item->image_small
            : '/upload/blank/100x100.webp';
    }

    /**
     * Получение всех модификаций
     * @param Shop_Item_Model $oShop_Item
     * @return Shop_Item_Model[]
     */
    public static function getAllModifications(Shop_Item_Model $oShop_Item): array
    {
        $oShop_Item_Modifications = $oShop_Item->Modifications;
        $oShop_Item_Modifications->queryBuilder()
            ->orderBy('name', 'asc');
        return $oShop_Item_Modifications->findAll();
    }

    /**
     * Фильтруем модификации без остатков
     * @return Shop_Item_Model[]
     */
    public static function filterRestModifications(array $aShop_Item_Modifications): array
    {
        if (!$aShop_Item_Modifications) {
            return [];
        }

        $restsMap = self::getRestsMap($aShop_Item_Modifications);
        self::applyRestsMap($aShop_Item_Modifications, $restsMap);

        $aRestModifications = [];
        foreach ($aShop_Item_Modifications as $oShop_Item_Modification) {
            $id = (int)($oShop_Item_Modification->shortcut_id ?: $oShop_Item_Modification->id);
            if (($restsMap[$id] ?? 0) > 0) {
                $aRestModifications[] = $oShop_Item_Modification;
            }
        }
        return $aRestModifications;
    }

    /**
     * Получение модификаций с остатками (можно вывести есть вообще модификации)
     */
    public static function getModifications(Shop_Item_Model $oShop_Item, bool $returnHasModifications = false): array
    {
        $aShop_Item_Modifications = self::getAllModifications($oShop_Item);
        $hasModifications = (bool)count($aShop_Item_Modifications);
        $aRestModifications = self::filterRestModifications($aShop_Item_Modifications);
        return $returnHasModifications
            ? [$aRestModifications, $hasModifications]
            : $aRestModifications;
    }

    /**
     * Получаем коллекцию доп. свойств
     */
    public static function propertyCollection(Shop_Item_Model $oShop_Item): array
    {
        $itemId = (int)$oShop_Item->id;
        if (array_key_exists($itemId, self::$propertyCollectionCache)) {
            return self::$propertyCollectionCache[$itemId];
        }

        $aProperties = self::getShopProperties((int)$oShop_Item->shop_id);
        if (!$aProperties) {
            return self::$propertyCollectionCache[$itemId] = [];
        }

        $byId = [];
        $byType = [];
        foreach ($aProperties as $oProperty) {
            $byId[(int)$oProperty->id] = $oProperty;
            $byType[(int)$oProperty->type][] = (int)$oProperty->id;
        }

        $valuesByProperty = [];
        foreach ($byType as $type => $propertyIds) {
            $Property_Controller_Value = Property_Controller_Value::factory($type);
            $oValues = Core_Entity::factory($Property_Controller_Value->getModelName());
            $oValues->queryBuilder()
                ->where('property_id', 'in', $propertyIds)
                ->where('entity_id', '=', $itemId);
            foreach ($oValues->findAll(FALSE) as $oValue) {
                $valuesByProperty[(int)$oValue->property_id][] = $oValue;
            }
        }

        $itemHref = null;
        $aValues = [];
        foreach ($aProperties as $oProperty) {
            $propertyId = (int)$oProperty->id;
            if (empty($valuesByProperty[$propertyId])) {
                continue;
            }
            foreach ($valuesByProperty[$propertyId] as $oValue) {
                if ((int)$oProperty->type === 2) {
                    if ($itemHref === null) {
                        $itemHref = $oShop_Item->getItemHref();
                    }
                    $file = $oValue->file ? $itemHref . $oValue->file : null;
                    $file_small = $oValue->file_small ? $itemHref . $oValue->file_small : null;
                    if (!$file && !$file_small) {
                        continue;
                    }
                    $aValue = [
                        'file' => $file,
                        'file_small' => $file_small,
                    ];
                } else {
                    if (!$value = $oValue->value) {
                        continue;
                    }
                    $aValue = [
                        'value' => $value,
                    ];
                }
                $aValues[] = [
                        'tag_name' => $oProperty->tag_name,
                        'name' => $oProperty->name,
                        'dir_id' => $oProperty->property_dir_id,
                        'dir_name' => self::propertyDirName((int)$oProperty->property_dir_id),
                        'type' => $oProperty->type,
                        'sorting' => $oProperty->sorting,
                        'valueSorting' => $oValue->sorting,
                    ] + $aValue;
            }
        }

        return self::$propertyCollectionCache[$itemId] = $aValues;
    }

    /**
     * Фильтруем коллекцию по полю и значению
     */
    public static function filterCollection(array $aProperties, string $field, string $value): array
    {
        foreach ($aProperties as $oProperty) {
            if (isset($oProperty[$field]) && $oProperty[$field] == $value) {
                $array[] = $oProperty;
            }
        }
        return $array ?? [];
    }

    /**
     * Получем массив свойств из коллекции по тегу
     */
    public static function collectionValuesByTag(array $aProperties, string $tagname): array
    {
        foreach ($aProperties as $aProperty) {
            if ($aProperty['tag_name'] == $tagname) {
                if ($aProperty['type'] == 2) {
                    $aValues[] = $aProperty['file'];
                } else {
                    $aValues[] = $aProperty['value'];
                }
            }
        }
        return $aValues ?? [];
    }

    /**
     * Получаем значение свойства из коллекции по тегу
     */
    public static function collectionValueByTag(array $aProperties, string $tagname)
    {
        return self::collectionValuesByTag($aProperties, $tagname)[0] ?? null;
    }

    /**
     * Получить массив свойств по тегу
     */
    public static function getPropertiesByTag(Shop_Item_Model $oShop_Item, string $tagname): array
    {
        $cacheKey = (int)$oShop_Item->shop_id . ':' . $tagname;
        if (array_key_exists($cacheKey, self::$propertiesByTagCache)) {
            return self::$propertiesByTagCache[$cacheKey];
        }

        $linkedObject = Core_Entity::factory('Shop_Item_Property_List', $oShop_Item->Shop->id);
        $oProperties = $linkedObject->Properties;
        $oProperties->queryBuilder()
            ->where('tag_name', '=', $tagname);

        return self::$propertiesByTagCache[$cacheKey] = $oProperties->findAll();
    }

    /**
     * Получить массив значений свойств по тегу
     */
    public static function propertiesByTag(Shop_Item_Model $oShop_Item, string $tagname): array
    {
        $aProperties = self::getPropertiesByTag($oShop_Item, $tagname);

        if ($aProperties) {
            foreach ($aProperties as $oProperty) {
                foreach ($oProperty->getValues($oShop_Item->id) as $oValue) {
                    if (get_class($oValue) == 'Property_Value_File_Model') {
                        $aValues[] = [
                            'file' => $oShop_Item->getItemHref() . $oValue->file,
                            'file_small' => $oShop_Item->getItemHref() . $oValue->file_small,
                        ];
                    } else {
                        $aValues[] = $oValue->value;
                    }
                }
            }
        }

        return $aValues ?? [];
    }

    /**
     * Получить объект свойства по тегу
     */
    public static function getPropertyByTag(Shop_Item_Model $oShop_Item, string $tagname)
    {
        return self::getPropertiesByTag($oShop_Item, $tagname)[0] ?? null;
    }

    /**
     * Получить значение свойства по тегу
     */
    public static function propertyByTag(Shop_Item_Model $oShop_Item, string $tagname)
    {
        $cacheKey = (int)$oShop_Item->id . ':' . $tagname;
        if (array_key_exists($cacheKey, self::$propertyValueCache)) {
            return self::$propertyValueCache[$cacheKey];
        }

        return self::$propertyValueCache[$cacheKey] = self::propertiesByTag($oShop_Item, $tagname)[0] ?? null;
    }

    /**
     * Записать значение свойства
     * @throws Core_Exception
     */
    public static function setPropertyValue(Shop_Item_Model $oShop_Item, Property_Model $oProperty, mixed $value): void
    {
        $Property_Controller_Value = Property_Controller_Value::factory($oProperty->type);
        $modelName = $Property_Controller_Value->getModelName();

        $oProperty_Values = Core_Entity::factory($modelName);
        $oProperty_Values->queryBuilder()
            ->where('property_id', '=', $oProperty->id)
            ->where('entity_id', '=', $oShop_Item->id);

        $aProperty_Values = $oProperty_Values->findAll();
        $oProperty_Value = $aProperty_Values[0] ?? null;

        if ($oProperty_Value && !$value) {
            $oProperty_Value->delete();
            self::invalidateItemPropertyCache((int)$oShop_Item->id, (string)$oProperty->tag_name);
            return;
        }

        if (!$oProperty_Value) {
            $oProperty_Value = Core_Entity::factory($modelName);
            $oProperty_Value->property_id = $oProperty->id;
            $oProperty_Value->entity_id = $oShop_Item->id;
        }

        $oProperty_Value->value = $value;
        $oProperty_Value->save();
        self::invalidateItemPropertyCache((int)$oShop_Item->id, (string)$oProperty->tag_name);
    }

    private static function invalidateItemPropertyCache(int $itemId, string $tagname = ''): void
    {
        unset(self::$propertyCollectionCache[$itemId]);
        if ($tagname !== '') {
            unset(self::$propertyValueCache[$itemId . ':' . $tagname]);
        }
    }

    /**
     * Записать значение свойства по тегу
     * @throws Core_Exception
     */
    public static function setPropertyValueByTag(Shop_Item_Model $oShop_Item, string $tagname, mixed $value): void
    {
        if ($oProperty = self::getPropertyByTag($oShop_Item, $tagname)) {
            self::setPropertyValue($oShop_Item, $oProperty, $value);
        }
    }

    /**
     * Сортировка товаров: "нет в наличии" убираем в конец списка
     * @param Shop_Item_Model[] $aShop_Items - массив товаров
     * @param bool $checkRedirect - проверять карточку-редирект
     * @return Shop_Item_Model[]
     */
    public static function sortByRest(array $aShop_Items, bool $checkRedirect = false): array
    {
        if (!$aShop_Items) {
            return [];
        }

        // Разворачиваем ярлыки до реальных товаров (одним IN)
        $shortcutIds = [];
        foreach ($aShop_Items as $oShop_Item) {
            if ($oShop_Item->shortcut_id) {
                $shortcutIds[] = (int)$oShop_Item->shortcut_id;
            }
        }
        $shortcutsById = [];
        if ($shortcutIds) {
            $shortcutIds = array_values(array_unique($shortcutIds));
            $oShortcuts = Core_Entity::factory('Shop_Item');
            $oShortcuts->queryBuilder()->where('id', 'in', $shortcutIds);
            foreach ($oShortcuts->findAll(FALSE) as $oShortcut) {
                $shortcutsById[(int)$oShortcut->id] = $oShortcut;
            }
        }

        $resolved = [];
        foreach ($aShop_Items as $oShop_Item) {
            if ($oShop_Item->shortcut_id) {
                $oShop_Item = $shortcutsById[(int)$oShop_Item->shortcut_id] ?? null;
                if (!$oShop_Item || !$oShop_Item->active) {
                    continue;
                }
            }
            $resolved[] = $oShop_Item;
        }

        if ($checkRedirect) {
            self::preloadPropertyTags($resolved, ['redirect']);
        }

        $restsMap = self::getRestsMap($resolved);
        self::applyRestsMap($resolved, $restsMap);

        $aNoRest = [];
        $aHasRest = [];
        $aRedirects = [];

        foreach ($resolved as $oShop_Item) {
            $id = (int)($oShop_Item->shortcut_id ?: $oShop_Item->id);
            $rest = $restsMap[$id] ?? 0.0;

            if ($checkRedirect && self::propertyByTag($oShop_Item, 'redirect')) {
                $oShop_Item->dataHasRest = true;
                $aRedirects[] = $oShop_Item;
            } elseif ($oShop_Item->price == 0 || $rest == 0) {
                $oShop_Item->dataHasRest = false;
                $aNoRest[] = $oShop_Item;
            } else {
                $oShop_Item->dataHasRest = true;
                $aHasRest[] = $oShop_Item;
            }
        }

        return array_merge($aHasRest, $aNoRest, $aRedirects);
    }
}
