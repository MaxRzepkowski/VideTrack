<?php

namespace App\Library;

/** A creator's pending notification keeps a title only while its provider still lists it. */
enum OrphanCheck: string
{
    case Maintenance = 'maintenance';
    case ProviderRemoval = 'provider_removal';
}
