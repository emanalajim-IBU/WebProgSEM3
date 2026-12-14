<?php

/** The sample users of the unit tests (same ids and roles as docs/building_management.sql). */
final class TestUsers
{
    public const ADMIN = ['user_id' => 1, 'full_name' => 'Eman Alajim', 'email' => 'admin@example.com', 'role' => 'admin', 'home_building_id' => null];
    public const LIAM = ['user_id' => 2, 'full_name' => 'Liam Novak', 'email' => 'liam.novak@example.com', 'role' => 'resident', 'home_building_id' => 1, 'stairway_id' => 1];
    public const SOFIA = ['user_id' => 3, 'full_name' => 'Sofia Marin', 'email' => 'sofia.marin@example.com', 'role' => 'resident', 'home_building_id' => 1, 'stairway_id' => 2];
    public const NOAH = ['user_id' => 4, 'full_name' => 'Noah Berg', 'email' => 'noah.berg@example.com', 'role' => 'resident', 'home_building_id' => 2, 'stairway_id' => 3];
    /** Manager of building 1 */
    public const ANA = ['user_id' => 6, 'full_name' => 'Ana Kovac', 'email' => 'ana.kovac@example.com', 'role' => 'manager', 'home_building_id' => null];
    /** Worker of buildings 1 and 2, lives nowhere */
    public const MARKO = ['user_id' => 8, 'full_name' => 'Marko Fixit', 'email' => 'marko.fixit@example.com', 'role' => 'worker', 'home_building_id' => null];

}
