<?php

/**
 * -------------------------------------------------------------------------
 * Plugin GLPI « Outils de Veille » (veilletool)
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Veilletool\Api;

/**
 * L'utilisateur n'a pas le droit de lire la veille (ou n'existe plus,
 * ou est désactivé).
 */
final class AccessDenied extends \RuntimeException
{
}
