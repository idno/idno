<?php

namespace Idno\Core {

    use Idno\Common\Component;
    use Idno\Common\ContentType;
    use Idno\Common\Plugin;

    class Statistics extends Component
    {
        public static function basic()
        {
            $basics = [
                'Users' => \Idno\Entities\User::count()
            ];

            // A class a content type only still lists (stored replies, which are status updates now) is shown only while the site holds some
            $own = [];
            foreach (\Idno\Common\ContentType::getRegistered() as $registered) {
                if ($registered instanceof ContentType) {
                    $own[$registered->getEntityClass()] = true;
                }
            }
            foreach (\Idno\Common\ContentType::getRegisteredClasses() as $type) {
                $count = call_user_func([$type, 'count']);
                if (isset($own[$type]) || $count > 0) {
                    $basics[$type] = $count;
                }
            }

            return $basics;
        }

        /**
         * Gather statistics.
         *
         * @param  $report string Named report to gather, or empty for all.
         * @return array
         */
        public static function gather($report = null)
        {

            $stats = [];

            // Add Basic report
            if (empty($report) || $report == 'Basic') {
                $stats['Basic'] = static::basic();
            }

            return \Idno\Core\Idno::site()->events()->triggerEvent(
                'statistics/gather', [
                'report' => $report
                ], $stats
            );
        }

    }

}

