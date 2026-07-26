# handlers/callbacks.py
from aiogram import types
from core.keyboards import KeyboardFactory

def register_handlers(bot):
    dp = bot.dp
    l10n = bot.l10n
    agents = bot.agents
    pending_questions = bot.pending_questions
    actions = bot.actions
    dialog_history = bot.dialog_history

    @dp.callback_query_handler(lambda c: c.data.startswith("answer_"))
    async def handle_answer_callback(callback: types.CallbackQuery):
        user_id = callback.from_user.id
        if str(user_id) not in agents:
            await callback.answer("✦ Access denied")
            return
        token = callback.data.split("_")[1]
        if token in pending_questions:
            actions[user_id] = {"action": "answer_user", "current_token": token}
            question = pending_questions[token]["message"]
            history_text = ""
            if token in dialog_history:
                history_text = "\n\n✦ Dialog history:\n"
                for msg in dialog_history[token]:
                    role = "✦ User" if msg["role"] == "user" else "✦ Agent"
                    history_text += f"{role}: {msg['text'][:100]}\n"
            await bot.bot.send_message(
                chat_id=user_id,
                text=l10n.get_text(user_id, "enter_reply", token=token, question=question, history=history_text),
                parse_mode="HTML",
                reply_markup=KeyboardFactory.get_keyboard("action", l10n.get_lang(user_id), True)
            )
        else:
            await bot.send_message(user_id, "no_pending_questions")
        await callback.answer()

    @dp.callback_query_handler(lambda c: c.data == "back_to_response")
    async def handle_back_callback(callback: types.CallbackQuery):
        user_id = callback.from_user.id
        if str(user_id) in agents:
            await bot.send_message(user_id, "response_menu")
        await callback.answer()