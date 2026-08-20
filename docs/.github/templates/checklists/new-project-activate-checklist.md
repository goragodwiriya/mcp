# เช็กลิสต์มาตรฐาน: เริ่มโปรเจ็กต์ใหม่ให้พร้อมใช้กับ Activate Project

เอกสารนี้เป็นเช็กลิสต์ทีละขั้น สำหรับย้ายชุดไฟล์มาตรฐานจากโฟลเดอร์ `.github/templates/` ไปใช้ในรีโปใหม่ และให้คำสั่ง Activate Project ทำงานได้สม่ำเสมอ

## เป้าหมาย
- ทำให้ทุกโปรเจ็กต์มีโครงสร้าง `.github` ที่เหมือนกัน
- ลดไฟล์ซ้ำซ้อน/ไฟล์ legacy ที่ทำให้สับสน
- บังคับให้ใช้กฎเดียวกัน: ฐานกลาง + กฎเฉพาะรีโป

## ส่วนที่ 1: ตรวจของเดิมก่อน
1. ตรวจว่ามีไฟล์เหล่านี้อยู่แล้วหรือไม่
   - `.github/copilot-instructions.md`
   - `.github/instructions/`
   - `.github/prompts/`
2. ถ้ามีไฟล์ instruction เก่าที่ไม่ใช้งานแล้ว ให้ย้ายออกก่อน (หรือเก็บไว้ในโฟลเดอร์ archive)
3. ยืนยันว่าใน `.github/` root ไม่มีไฟล์ instruction ซ้ำกับไฟล์ใน `.github/instructions/`

## ส่วนที่ 2: คัดลอกไฟล์มาตรฐานจาก templates
1. คัดลอกไฟล์ base instruction
   - จาก `.github/templates/instructions/project-kb-template.instructions.md`
   - ไปยัง `.github/instructions/repo-<project-name>.instructions.md` (ใช้เป็นฐานแล้วค่อยปรับ)
2. ใช้ไฟล์ `.github/instructions/base-nowjs-kotchasan.instructions.md` เมื่อโปรเจ็กต์อยู่บนสแต็ก Now.js + Kotchasan
3. สร้าง/อัปเดต `.github/copilot-instructions.md` ให้ชี้ไปไฟล์ active จริงเท่านั้น
4. สร้าง/อัปเดต `.github/prompts/activate-project.prompt.md` ให้ระบุชื่อโปรเจ็กต์จริง

## ส่วนที่ 3: ปรับค่าให้ตรงโปรเจ็กต์ใหม่
1. ในไฟล์ repo instruction ให้แก้ข้อมูลต่อไปนี้
   - ชื่อรีโป
   - entry points ของระบบ
   - คำสั่ง build/run/test/debug
   - แหล่ง docs และ source-of-truth
2. ใน activate prompt ให้แก้
   - `description`
   - รายการไฟล์ที่ต้องตรวจ
   - รายการไฟล์ที่อนุญาตให้ซ่อม/สร้าง
3. ใน copilot instructions index ให้แก้
   - รายชื่อไฟล์ active
   - ลำดับการใช้กฎ (base ก่อน แล้ว repo-specific)

## ส่วนที่ 4: ตรวจความสะอาดก่อนใช้งานจริง
1. ตรวจว่าใน `.github/` เหลือเฉพาะไฟล์ active + templates ที่ตั้งใจเก็บ
2. ค้นหาคำที่ไม่ต้องการทั่ว `.github/` (เช่น ชื่อรีโปเก่า)
3. ยืนยันว่าไม่มีการอ้างอิงไฟล์ที่ไม่มีอยู่จริง
4. ยืนยันว่า activate prompt ไม่สั่งแก้ไฟล์นอกขอบเขต activation

## ส่วนที่ 5: ทดสอบการ activate
1. รัน MCP: `project_activate(repo_path=<absolute-path>, apply=true)` หรือ prompt Activate Project
2. ตรวจว่ามีไฟล์ `AGENTS.md` และ `.github/instructions/repo-<project>.instructions.md`
3. รัน `project_bootstrap(project=<project>)` และ `handoff_status(project=<project>)`
4. ตรวจผลลัพธ์ว่ามีข้อมูลครบ 5 อย่าง
   - Project identity และ stack
   - คำสั่ง build/run/test/debug
   - รายการไฟล์ที่สร้างหรืออัปเดต
   - กฎสำคัญของรีโป
   - missing setup หรือ blockers
3. ถ้าผลลัพธ์ไม่ครบ ให้แก้ prompt ก่อน แล้วทดสอบซ้ำ

## เกณฑ์ผ่าน (Definition of Done)
- โครงสร้าง `.github` ชัดเจน: active กับ template แยกกัน
- ไม่มีไฟล์ legacy ที่ทำให้ agent สับสน
- activate prompt ใช้งานได้จริงกับไฟล์ของรีโปนั้น
- เอกสารใน `.github/templates/README.md` ถูกอัปเดตตามสภาพล่าสุด