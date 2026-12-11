<?php

trait DatabaseGuard
{
    private function guard(callable $work)
    {
        try {
            return $work();
        } catch (mysqli_sql_exception $error) {
            throw new UserStoreException('The site database could not complete the request. Try again later.');
        }
    }

    private function exists(string $column, string $value): bool
    {
        $statement = $this->db->prepare('SELECT 1 FROM `' . $this->config->tablePrefix() . 'users` WHERE ' . $column . ' = ? LIMIT 1');
        $statement->bind_param('s', $value);
        $statement->execute();
        return $statement->get_result()->fetch_row() !== null;
    }
}
