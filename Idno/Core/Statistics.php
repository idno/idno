<?php

namespace Idno\Core {

    use Idno\Common\Component;
    use Idno\Common\ContentType;
    use Idno\Common\Plugin;

    /**
     * Gathers the numbers shown on the administrator's statistics page.
     *
     * Plugins add their own reports by listening to the `statistics/gather` event.
     */
    class Statistics extends Component
    {
        /**
         * The basic report: how many users the site has and how many posts it holds of each content type.
         *
         * A content type that no registered type owns any more (stored replies, which are status updates now)
         * is counted only while the site still holds some.
         *
         * @return array<string,int> Counts by label (`Users`, then each entity class name).
         */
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
         * Gathers statistics: the basic report plus whatever listeners of `statistics/gather` add.
         *
         * @param  string|null $report The name of one report to gather, or empty for all of them. Only the
         *                             basic report is named `Basic`. The name is passed on to the listeners.
         * @return array The reports by name, each an array of labels and values.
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

