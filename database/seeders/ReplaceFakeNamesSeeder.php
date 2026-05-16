<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class ReplaceFakeNamesSeeder extends Seeder
{
    private array $firstNames = [
        'Amit',
        'Rahul',
        'Priya',
        'Sneha',
        'Arjun',
        'Rohit',
        'Neha',
        'Karan',
        'Anjali',
        'Vikram',
        'Isha',
        'Manish',
        'Pooja',
        'Sanjay',
        'Deepak',
        'Aakash',
        'Nikhil',
        'Riya',
        'Sonia',
        'Varun',
        'Abhishek',
        'Kavita',
        'Meera',
        'Aditya',
        'Siddharth',
        'Tanya',
        'Rakesh',
        'Shivani',
        'Harsh',
        'Divya',
        'Mohit',
        'Nisha',
        'Tarun',
        'Payal',
        'Yash',
        'Komal',
        'Rajesh',
        'Simran',
        'Ankit',
        'Swati',
        'Gaurav',
        'Preeti',
        'Lokesh',
        'Alok',
        'Bhavna',
        'Chirag',
        'Dinesh',
        'Ekta',
        'Farhan',
        'Gopal',
        'Hema',
        'Irfan',
        'Jatin',
        'Kunal',
        'Lalit',
        'Mitali',
        'Naveen',
        'Omkar',
        'Prakash',
        'Ritu',
        'Sachin',
        'Tanvi',
        'Umesh',
        'Vandana',
        'Wasim',
        'Yogesh',
        'Zoya'
    ];

    private array $lastNames = [
        'Sharma',
        'Verma',
        'Patel',
        'Reddy',
        'Singh',
        'Mehta',
        'Jain',
        'Agarwal',
        'Kapoor',
        'Nair',
        'Das',
        'Gupta',
        'Chatterjee',
        'Kulkarni',
        'Bansal',
        'Chauhan',
        'Desai',
        'Dubey',
        'Gill',
        'Ghosh',
        'Iyer',
        'Joshi',
        'Khatri',
        'Malhotra',
        'Menon',
        'Mishra',
        'Mukherjee',
        'Naidu',
        'Pandey',
        'Pillai',
        'Rana',
        'Roy',
        'Saxena',
        'Sheikh',
        'Shukla',
        'Sinha',
        'Thakur',
        'Tripathi',
        'Upadhyay',
        'Vyas',
        'Wadhwa',
        'Yadav',
        'Ansari',
        'Bose',
        'Choudhury',
        'Dutta',
        'Fernandes',
        'George',
        'Kohli',
        'Lal',
        'Mathew',
        'Nanda',
        'Pathak',
        'Qureshi',
        'Rastogi',
        'Sawant',
        'Tiwari',
        'Usman',
        'Varma',
        'Zaidi'
    ];

    private function randomName(): string
    {
        return $this->firstNames[array_rand($this->firstNames)]
            . ' ' .
            $this->lastNames[array_rand($this->lastNames)];
    }

    public function run(): void
    {
        $updated = 0;

        DB::beginTransaction();

        try {
            User::query()
                ->where(function ($q) {
                    $q->where('name', 'like', 'League Test User%')
                        ->orWhere('email', 'like', 'league_test_user%');
                })
                ->orderBy('id')
                ->chunkById(500, function ($users) use (&$updated) {

                    foreach ($users as $user) {
                        $user->update([
                            'name' => $this->randomName()
                        ]);

                        $updated++;
                    }
                });

            DB::commit();

            $this->command->info("✅ Updated {$updated} users with realistic names.");
        } catch (\Throwable $e) {

            DB::rollBack();

            $this->command->error("❌ Seeder failed: " . $e->getMessage());
        }
    }
}
