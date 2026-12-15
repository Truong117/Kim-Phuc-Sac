<?php

namespace App\Enums;

enum NotificationReferenceType: string
{
    case DAILY_REPORT = 'DAILY_REPORT';
    case TASK = 'TASK';
    case WEBSITE_LEAD = 'WEBSITE_LEAD';
}
