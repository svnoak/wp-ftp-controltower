<?php

class MultisiteBlogs
{
    public const LIMIT = 500;

    public static function list(WpConfig $config): array
    {
        $db = SiteConnection::open($config, true);
        $prefix = $config->tablePrefix();
        $result = $db->query('SELECT blog_id, domain, path, archived, spam FROM `' . $prefix . 'blogs` WHERE deleted = 0 ORDER BY blog_id LIMIT ' . (self::LIMIT + 1));
        $rows = $result->fetch_all(MYSQLI_ASSOC);
        $blogs = [];
        foreach (array_slice($rows, 0, self::LIMIT) as $row) {
            $blogId = (int) $row['blog_id'];
            $optionsTable = $prefix . ($blogId === 1 ? '' : $blogId . '_') . 'options';
            $name = 'siteurl';
            try {
                $statement = $db->prepare('SELECT option_value FROM `' . $optionsTable . '` WHERE option_name = ?');
                $statement->bind_param('s', $name);
                $statement->execute();
                $url = $statement->get_result()->fetch_row();
            } catch (mysqli_sql_exception $error) {
                $url = null;
            }
            $blogs[] = [
                'blogId' => $blogId,
                'domain' => $row['domain'],
                'path' => $row['path'],
                'url' => $url === null ? null : $url[0],
                'archived' => $row['archived'] === '1',
                'spam' => (int) $row['spam'] === 1,
            ];
        }
        return ['blogs' => $blogs, 'cut' => count($rows) > self::LIMIT];
    }
}
