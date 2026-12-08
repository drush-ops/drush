<?php

declare(strict_types=1);

namespace Drupal\drush_requirements_class\Install\Requirements;

use Drupal\Core\Extension\InstallRequirementsInterface;
use Drupal\Core\Extension\Requirement\RequirementSeverity;

/**
 * Install time requirements for the drush_requirements_class module.
 */
class DrushRequirementsClassRequirements implements InstallRequirementsInterface
{
    /**
     * {@inheritdoc}
     */
    public static function getRequirements(): array
    {
        $requirements = [];
        if (getenv('UNISH_FAIL_INSTALL_REQUIREMENTS') === 'drush_requirements_class') {
            $requirements['drush_requirements_class'] = [
                'title' => t('Drush requirements class: installation failure'),
                'description' => t('Class install requirements not met.'),
                'severity' => RequirementSeverity::Error,
            ];
        }

        return $requirements;
    }
}
