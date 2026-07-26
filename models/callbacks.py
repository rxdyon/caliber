# handlers/callbacks.py
import time
import logging
from datetime import datetime
from aiogram import types
from core.config import Config
from core.keyboards import KeyboardFactory
from models.action import ActionType, ActionContext, QuestionAction

def register_handlers(bot):
    """Регистрация всех callback обработчиков"""
    dp = bot.dp
    l10n = bot.l10n
    storage = bot.storage
    agents = bot.agents
    pending_questions = bot.pending_questions
    actions = bot.actions
    dialog_history = bot.dialog_history
    msg_links = bot.msg_links
    active_dialogs = bot.active_dialogs
    invites = bot.invites

    # ==================== ОТВЕТ НА ВОПРОС ====================
    @dp.callback_query_handler(lambda c: c.data.startswith("answer_"))
    async def handle_answer_callback(callback: types.CallbackQuery):
        """Выбор вопроса для ответа"""
        user_id = callback.from_user.id
        if str(user_id) not in agents:
            await callback.answer("✦ Access denied")
            return
        
        token = callback.data.split("_")[1]
        if token in pending_questions:
            # Сохраняем контекст действия
            actions[user_id] = {
                "action": "answer_user",
                "current_token": token,
                "type": ActionType.ANSWER_USER.value
            }
            
            question = pending_questions[token]["message"]
            history_text = ""
            if token in dialog_history:
                history_text = "\n\n✦ Dialog history:\n"
                for msg in dialog_history[token][-10:]:
                    role = "✦ User" if msg["role"] == "user" else "✦ Agent"
                    history_text += f"{role}: {msg['text'][:100]}\n"
            
            await bot.bot.send_message(
                chat_id=user_id,
                text=l10n.get_text(
                    user_id, 
                    "enter_reply", 
                    token=token, 
                    question=question, 
                    history=history_text
                ),
                parse_mode="HTML",
                reply_markup=KeyboardFactory.get_keyboard("action", l10n.get_lang(user_id), True)
            )
            await callback.answer("✦ Enter your reply")
        else:
            await bot.send_message(user_id, "no_pending_questions")
            await callback.answer()

    # ==================== ЗАКРЫТИЕ ТИКЕТА ====================
    @dp.callback_query_handler(lambda c: c.data.startswith("close_"))
    async def handle_close_callback(callback: types.CallbackQuery):
        """Закрытие тикета через callback"""
        user_id = callback.from_user.id
        if str(user_id) not in agents:
            await callback.answer("✦ Access denied")
            return
        
        token = callback.data.split("_")[1]
        if token in pending_questions:
            target_user = pending_questions[token]["user_id"]
            
            # Удаляем тикет
            del pending_questions[token]
            storage.save(Config.TOKENS_FILE, pending_questions)
            
            # Очищаем связанные данные
            if target_user in active_dialogs:
                del active_dialogs[target_user]
            if token in dialog_history:
                del dialog_history[token]
            
            # Обновляем сообщение
            try:
                await bot.bot.edit_message_text(
                    chat_id=callback.message.chat.id,
                    message_id=callback.message.message_id,
                    text=f"✦ Ticket {token[:8]} closed by @{user_id}",
                    parse_mode="HTML"
                )
            except:
                pass
            
            # Уведомляем пользователя
            try:
                await bot.bot.send_message(
                    chat_id=target_user,
                    text=l10n.get_text(target_user, "ticket_closed"),
                    parse_mode="HTML"
                )
            except:
                pass
            
            await callback.answer("✦ Ticket closed!")
        else:
            await callback.answer("✦ Ticket not found", show_alert=True)

    # ==================== ВОЗВРАТ В МЕНЮ ОТВЕТОВ ====================
    @dp.callback_query_handler(lambda c: c.data == "back_to_response")
    async def handle_back_callback(callback: types.CallbackQuery):
        """Возврат в меню ответов"""
        user_id = callback.from_user.id
        if str(user_id) in agents:
            await bot.send_message(user_id, "response_menu", "response")
        await callback.answer()

    # ==================== ВОЗВРАТ В АДМИН-ПАНЕЛЬ ====================
    @dp.callback_query_handler(lambda c: c.data == "back_to_admin")
    async def handle_back_admin_callback(callback: types.CallbackQuery):
        """Возврат в админ-панель"""
        user_id = callback.from_user.id
        if str(user_id) in agents:
            await bot.send_message(user_id, "admin_panel", "admin")
        await callback.answer()

    # ==================== ВОЗВРАТ В УПРАВЛЕНИЕ АГЕНТАМИ ====================
    @dp.callback_query_handler(lambda c: c.data == "back_to_manage_agents")
    async def handle_back_agents_callback(callback: types.CallbackQuery):
        """Возврат в управление агентами"""
        user_id = callback.from_user.id
        if str(user_id) in agents and agents[str(user_id)].get("role") in ["admin", "manager"]:
            await bot.send_message(user_id, "manage_agents", "manage_agents")
        await callback.answer()

    # ==================== ВОЗВРАТ В МОДЕРАЦИЮ ====================
    @dp.callback_query_handler(lambda c: c.data == "back_to_moderate")
    async def handle_back_moderate_callback(callback: types.CallbackQuery):
        """Возврат в меню модерации"""
        user_id = callback.from_user.id
        if str(user_id) in agents and agents[str(user_id)].get("role") in ["admin", "manager"]:
            await bot.send_message(user_id, "moderate_menu", "moderate")
        await callback.answer()

    # ==================== ОТМЕНА ДЕЙСТВИЯ ====================
    @dp.callback_query_handler(lambda c: c.data == "cancel_action")
    async def handle_cancel_action_callback(callback: types.CallbackQuery):
        """Отмена текущего действия"""
        user_id = callback.from_user.id
        actions.pop(user_id, None)
        await bot.send_message(user_id, "cancel", "main")
        await callback.answer("✦ Action cancelled")

    # ==================== ПАГИНАЦИЯ ДЛЯ ВОПРОСОВ ====================
    @dp.callback_query_handler(lambda c: c.data.startswith("page_"))
    async def handle_page_callback(callback: types.CallbackQuery):
        """Пагинация списка вопросов"""
        user_id = callback.from_user.id
        if str(user_id) not in agents:
            await callback.answer("✦ Access denied")
            return
        
        page = int(callback.data.split("_")[1])
        items_per_page = 5
        questions_list = list(pending_questions.items())
        total_pages = (len(questions_list) + items_per_page - 1) // items_per_page
        
        if page < 1 or page > total_pages:
            await callback.answer("✦ Invalid page")
            return
        
        start = (page - 1) * items_per_page
        end = start + items_per_page
        page_items = questions_list[start:end]
        
        text = f"✦ ACTIVE TICKETS (Page {page}/{total_pages}):\n\n"
        for token, data in page_items:
            raw_time = str(data.get('timestamp', '—'))
            display_time = raw_time.split()[-1] if "-" in raw_time else raw_time
            text += f"✦ Token: {token[:8]}... | ID: {data.get('user_id', '—')} | Time: {display_time}\n"
        
        # Клавиатура с пагинацией
        keyboard = types.InlineKeyboardMarkup(row_width=3)
        nav_buttons = []
        if page > 1:
            nav_buttons.append(types.InlineKeyboardButton("◀ PREV", callback_data=f"page_{page-1}"))
        nav_buttons.append(types.InlineKeyboardButton(f"{page}/{total_pages}", callback_data="noop"))
        if page < total_pages:
            nav_buttons.append(types.InlineKeyboardButton("NEXT ▶", callback_data=f"page_{page+1}"))
        keyboard.row(*nav_buttons)
        keyboard.row(
            types.InlineKeyboardButton("✦ ANSWER", callback_data="answer_question"),
            types.InlineKeyboardButton("◀ BACK", callback_data="back_to_response")
        )
        
        try:
            await bot.bot.edit_message_text(
                chat_id=callback.message.chat.id,
                message_id=callback.message.message_id,
                text=text,
                reply_markup=keyboard,
                parse_mode="HTML"
            )
        except:
            await bot.bot.send_message(
                chat_id=user_id,
                text=text,
                reply_markup=keyboard,
                parse_mode="HTML"
            )
        await callback.answer()

    # ==================== ВЫБОР ДЕЙСТВИЯ МОДЕРАЦИИ ====================
    @dp.callback_query_handler(lambda c: c.data.startswith("mod_"))
    async def handle_moderation_callback(callback: types.CallbackQuery):
        """Выбор действия модерации"""
        user_id = callback.from_user.id
        if str(user_id) not in agents or agents[str(user_id)].get("role") not in ["admin", "manager"]:
            await callback.answer("✦ Access denied")
            return
        
        action = callback.data.split("_")[1]
        actions[user_id] = {"action": action}
        
        await bot.bot.send_message(
            chat_id=user_id,
            text=l10n.get_text(
                user_id,
                "enter_user_id",
                action=action.upper()
            ),
            parse_mode="HTML",
            reply_markup=KeyboardFactory.get_keyboard("action", l10n.get_lang(user_id), True)
        )
        await callback.answer(f"✦ Enter user ID for {action}")

    # ==================== ВЫБОР РОЛИ ДЛЯ АГЕНТА ====================
    @dp.callback_query_handler(lambda c: c.data.startswith("role_"))
    async def handle_role_callback(callback: types.CallbackQuery):
        """Выбор роли для агента"""
        user_id = callback.from_user.id
        if str(user_id) not in agents or agents[str(user_id)].get("role") not in ["admin", "manager"]:
            await callback.answer("✦ Access denied")
            return
        
        role = callback.data.split("_")[1]
        target_id = actions.get(user_id, {}).get("target_id")
        
        if not target_id:
            await callback.answer("✦ No target user selected", show_alert=True)
            return
        
        # Назначаем роль
        agents[str(target_id)] = {"role": role}
        storage.save(Config.AGENTS_FILE, agents)
        
        await bot.bot.edit_message_text(
            chat_id=callback.message.chat.id,
            message_id=callback.message.message_id,
            text=f"✦ User {target_id} assigned role {role}!",
            parse_mode="HTML"
        )
        await bot.send_message(user_id, "agent_added", "admin", role=role.capitalize(), agent_id=target_id)
        await callback.answer(f"✦ Role {role} assigned!")

    @dp.callback_query_handler(lambda c: c.data.startswith("confirm_remove_"))
    async def handle_confirm_remove_callback(callback: types.CallbackQuery):
        user_id = callback.from_user.id
        if str(user_id) not in agents or agents[str(user_id)].get("role") not in ["admin", "manager"]:
            await callback.answer("✦ Access denied")
            return
        
        target_id = int(callback.data.split("_")[2])
        
        if str(target_id) in agents:
            role = agents[str(target_id)]["role"]
            del agents[str(target_id)]
            storage.save(Config.AGENTS_FILE, agents)
            
            await bot.bot.edit_message_text(
                chat_id=callback.message.chat.id,
                message_id=callback.message.message_id,
                text=f"✦ Agent {target_id} removed successfully!",
                parse_mode="HTML"
            )
            await bot.send_message(user_id, "agent_removed", "admin", role=role.capitalize(), agent_id=target_id)
            await callback.answer("✦ Agent removed")
        else:
            await callback.answer("✦ Agent not found", show_alert=True)

    @dp.callback_query_handler(lambda c: c.data.startswith("confirm_invite_"))
    async def handle_confirm_invite_callback(callback: types.CallbackQuery):
        user_id = callback.from_user.id
        if str(user_id) not in agents or agents[str(user_id)].get("role") not in ["admin", "manager"]:
            await callback.answer("✦ Access denied")
            return
        
        token = callback.data.split("_")[2]
        if token in invites:
            invite = invites[token]
            role = invite["role"]
            expires_at = datetime.fromtimestamp(invite["expires_at"]).strftime('%d.%m.%Y %H:%M')
            
            await bot.bot.edit_message_text(
                chat_id=callback.message.chat.id,
                message_id=callback.message.message_id,
                text=(
                    f"✦ INVITE CONFIRMED!\n"
                    f"Token: {token}\n"
                    f"Role: {role}\n"
                    f"Expires: {expires_at}\n"
                    f"Link: {invite['invite_link']}"
                ),
                parse_mode="HTML"
            )
            await callback.answer("✦ Invite confirmed!")
        else:
            await callback.answer("✦ Invite not found", show_alert=True)

    @dp.callback_query_handler(lambda c: c.data == "noop")
    async def handle_noop_callback(callback: types.CallbackQuery):
        await callback.answer()

    @dp.callback_query_handler(lambda c: c.data.startswith("lang_"))
    async def handle_lang_callback(callback: types.CallbackQuery):
        user_id = callback.from_user.id
        lang = callback.data.split("_")[1]
        
        if l10n.set_lang(user_id, lang):
            await bot.bot.edit_message_text(
                chat_id=callback.message.chat.id,
                message_id=callback.message.message_id,
                text=l10n.get_text(user_id, "language_changed"),
                parse_mode="HTML"
            )
            await callback.answer(f"✦ Language changed to {lang.upper()}")
        else:
            await callback.answer("✦ Language not supported", show_alert=True)

    @dp.callback_query_handler(lambda c: c.data.startswith("agent_stats_"))
    async def handle_agent_stats_callback(callback: types.CallbackQuery):
        """Показать статистику по агенту"""
        user_id = callback.from_user.id
        if str(user_id) not in agents or agents[str(user_id)].get("role") not in ["admin", "manager"]:
            await callback.answer("✦ Access denied")
            return
        
        agent_id = int(callback.data.split("_")[2])
        logs = storage.load(Config.LOGS_FILE, [])
        agent_logs = [l for l in logs if l.get("agent_id") == agent_id]
        
        if not agent_logs:
            await callback.answer("✦ No logs for this agent")
            return
        
        total = len(agent_logs)
        last_reply = agent_logs[-1]["timestamp"] if agent_logs else "Never"
        
        text = f"✦ STATS FOR AGENT {agent_id}:\n"
        text += f"✦ Total replies: {total}\n"
        text += f"✦ Last reply: {last_reply}\n"
        
        await bot.bot.edit_message_text(
            chat_id=callback.message.chat.id,
            message_id=callback.message.message_id,
            text=text,
            parse_mode="HTML"
        )
        await callback.answer()