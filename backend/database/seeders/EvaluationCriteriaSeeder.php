<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class EvaluationCriteriaSeeder extends Seeder
{
    public function run(): void
    {
        $criteria = [
            [
                'technical_knowledge', 'Technical Knowledge Acquisition', 'اكتساب المعرفة التقنية',
                'Understanding of concepts, tools, technologies, and procedures covered during training.',
                'فهم المفاهيم والأدوات والتقنيات والإجراءات التي تناولها التدريب.',
            ],
            [
                'practical_application', 'Practical Application of Skills', 'التطبيق العملي للمهارات',
                'Ability to apply learned knowledge to practical tasks, exercises, or projects.',
                'القدرة على تطبيق المعرفة المكتسبة في المهام أو التمارين أو المشاريع العملية.',
            ],
            [
                'problem_solving', 'Problem-Solving and Troubleshooting', 'حل المشكلات وتشخيص الأعطال',
                'Ability to analyze issues, identify root causes, and think of effective solutions.',
                'القدرة على تحليل المشكلات وتحديد أسبابها الجذرية والتفكير في حلول فعالة.',
            ],
            [
                'technical_deliverables', 'Quality of Technical Deliverables', 'جودة المخرجات التقنية',
                'Accuracy, completeness, attention to detail, and adherence to technical standards.',
                'الدقة والاكتمال والاهتمام بالتفاصيل والالتزام بالمعايير التقنية.',
            ],
            [
                'learning_progress', 'Learning Progress and Skill Development', 'التقدم في التعلم وتطوير المهارات',
                'Improvement demonstrated throughout the internship and ability to learn new concepts quickly.',
                'التحسن الملحوظ طوال فترة التدريب والقدرة على تعلم مفاهيم جديدة بسرعة.',
            ],
            [
                'communication_teamwork', 'Communication and Teamwork', 'التواصل والعمل الجماعي',
                'Effectiveness in communicating with colleagues and supervisors, collaborating with team members, sharing knowledge, and participating in discussions.',
                'فعالية التواصل مع الزملاء والمشرفين والتعاون مع أعضاء الفريق ومشاركة المعرفة والمشاركة في النقاشات.',
            ],
            [
                'professional_commitment', 'Professional Attitude and Commitment', 'السلوك المهني والالتزام',
                'Punctuality, reliability, initiative, responsibility, willingness to learn, responsiveness to feedback, and overall commitment to assigned tasks.',
                'الالتزام بالمواعيد والموثوقية والمبادرة وتحمل المسؤولية والاستعداد للتعلم والتجاوب مع الملاحظات والالتزام العام بالمهام المسندة.',
            ],
        ];

        foreach ($criteria as $index => [$code, $nameEn, $nameAr, $descriptionEn, $descriptionAr]) {
            DB::table('evaluation_criteria')->insertOrIgnore([
                'code' => $code,
                'name_en' => $nameEn,
                'name_ar' => $nameAr,
                'description_en' => $descriptionEn,
                'description_ar' => $descriptionAr,
                'weight' => 1,
                'display_order' => $index + 1,
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }
}
