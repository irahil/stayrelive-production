<?php

declare(strict_types=1);

namespace Drupal\propertyfile\Routing;

use Drupal\Core\Routing\RouteSubscriberBase;
use Symfony\Component\Routing\RouteCollection;

/**
 * Shows the propertyfile page in the admin theme, like its add/edit forms.
 */
final class RouteSubscriber extends RouteSubscriberBase {

  /**
   * {@inheritdoc}
   */
  protected function alterRoutes(RouteCollection $collection): void {
    if ($route = $collection->get('entity.propertyfile.canonical')) {
      $route->setOption('_admin_route', TRUE);
    }
  }

}
