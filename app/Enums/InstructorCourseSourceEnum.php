<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Where an instructor course comes from.
 *
 * A course may exist in both sources (matched by the IMS course code), in the
 * Shop only, or in the IMS only. Only a Shop-backed course has a product page,
 * a thumbnail and a delivery option.
 */
enum InstructorCourseSourceEnum: string
{
    case SHOP_IMS = 'shop_ims';
    case SHOP     = 'shop';
    case IMS      = 'ims';
}
